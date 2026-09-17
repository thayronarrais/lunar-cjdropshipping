<?php

declare(strict_types=1);

namespace Thayron\LunarCjDropshipping\Actions;

use Lunar\Models\Channel;
use Lunar\Models\Currency;
use Lunar\Models\ProductType;
use Thayron\LunarCjDropshipping\Enums\CandidateStatus;
use Thayron\LunarCjDropshipping\Exceptions\ListingException;
use Thayron\LunarCjDropshipping\Jobs\ImportProductJob;
use Thayron\LunarCjDropshipping\Listing\Listing;
use Thayron\LunarCjDropshipping\Models\Candidate;
use Thayron\LunarCjDropshipping\Pricing\ListingPriceCalculator;
use Thayron\LunarCjDropshipping\Pricing\VatResolver;
use Thayron\LunarCjDropshipping\Support\ListingMarkets;

final class ConfirmListing
{
    public function __construct(
        private readonly ListingPriceCalculator $prices,
        private readonly VatResolver $vat,
        private readonly ListingMarkets $markets,
    ) {}

    /**
     * @throws ListingException
     */
    public function handle(Candidate $candidate, Listing $listing, bool $acceptNegativeMargin): void
    {
        if (! in_array($candidate->status, [CandidateStatus::Pending, CandidateStatus::Failed], true)) {
            throw ListingException::because('not_confirmable');
        }

        $name = trim($listing->name);

        if ($name === '') {
            throw ListingException::because('name_required');
        }

        if (mb_strlen($name) > 255) {
            throw ListingException::because('name_too_long');
        }

        if (preg_match('/^[A-Z]{2}$/', $listing->shipFromCountry) !== 1 || preg_match('/^[A-Z]{2}$/', $listing->shipToCountry) !== 1) {
            throw ListingException::because('countries_required');
        }

        $currency = Currency::query()->where('code', $listing->currencyCode)->where('enabled', true)->first()
            ?? throw ListingException::because('currency_invalid');

        if (trim($listing->shippingMethod) === '') {
            throw ListingException::because('method_required');
        }

        if (! ProductType::query()->whereKey($listing->productTypeId)->exists()) {
            throw ListingException::because('product_type_required');
        }

        if ($listing->channelIds === []) {
            throw ListingException::because('sites_required');
        }

        if (Channel::query()->whereIn('id', $listing->channelIds)->count() !== count($listing->channelIds)) {
            throw ListingException::because('sites_invalid');
        }

        $this->markets->validate($listing);

        $selected = $listing->selectedVariants();

        if ($selected === []) {
            throw ListingException::because('no_variants');
        }

        $vat = $this->vat->forCountry($listing->shipToCountry);
        $negative = false;
        $decimals = (int) $currency->decimal_places;

        foreach ($selected as $variant) {
            if (! $this->isAmount($variant->price) || bccomp($variant->price, '0', 2) <= 0) {
                throw ListingException::because('price_required');
            }

            if ($this->exceedsDecimalPlaces($variant->price, $decimals)) {
                throw ListingException::because('price_precision', ['decimals' => (string) $decimals]);
            }

            if (! $this->isAmount($variant->shippingCostUsd)) {
                throw ListingException::because('shipping_missing', ['sku' => $variant->vid]);
            }

            if (! $this->isAmount($variant->costUsd)) {
                throw ListingException::because('cost_missing', ['sku' => $variant->vid]);
            }

            $margin = $this->prices->margin($variant->price, $variant->costUsd, $variant->shippingCostUsd, $currency, $vat);
            $negative = $negative || ($margin !== null && bccomp($margin, '0', 2) < 0);
        }

        if ($negative && ! $acceptNegativeMargin) {
            throw ListingException::because('negative_margin');
        }

        $candidate->forceFill([
            'name' => $name,
            'listing' => $listing->toArray(),
            'listed_at' => now(),
            'status' => CandidateStatus::Approved,
            'error' => null,
        ])->save();

        ImportProductJob::dispatch($candidate);
    }

    private function isAmount(?string $amount): bool
    {
        return $amount !== null && preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $amount) === 1;
    }

    private function exceedsDecimalPlaces(string $price, int $decimals): bool
    {
        $fraction = str_contains($price, '.') ? substr(strrchr($price, '.') ?: '.', 1) : '';

        return mb_strlen($fraction) > $decimals;
    }
}
