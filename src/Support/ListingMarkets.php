<?php

declare(strict_types=1);

namespace Thayron\LunarCjDropshipping\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Lunar\Models\Channel;
use Lunar\Models\Country;
use Lunar\Models\Currency;
use Thayron\LunarCjDropshipping\Exceptions\ListingException;
use Thayron\LunarCjDropshipping\Listing\Listing;

/** Validates the single destination/currency offer against explicitly configured storefronts. */
final class ListingMarkets
{
    public function validate(Listing $listing): void
    {
        if (! Schema::hasTable('storefront_channels')) {
            return;
        }

        if ($listing->channelIds === []) {
            throw ListingException::because('sites_required');
        }

        $channels = Channel::query()->whereIn('id', $listing->channelIds)->get();
        if ($channels->count() !== count($listing->channelIds)) {
            throw ListingException::because('sites_invalid');
        }
        if ($channels->count() > 1) {
            throw ListingException::because('site_shared_price');
        }

        $stores = DB::table('storefront_channels')->whereIn('channel_id', $listing->channelIds)->get()->keyBy('channel_id');
        $currencies = Currency::query()->whereIn('id', $stores->pluck('currency_id')->filter())->where('enabled', true)->pluck('code', 'id');
        $destination = Country::query()->where('iso2', $listing->shipToCountry)->value('iso3');

        foreach ($channels as $channel) {
            $store = $stores->get($channel->id);
            $currency = $store ? $currencies->get($store->currency_id) : null;
            $countries = $store ? json_decode($store->countries ?? 'null', true) : null;

            if (! $store || ! $currency || ! is_array($countries) || $countries === []) {
                throw ListingException::because('site_market_missing', ['site' => $channel->name]);
            }

            if ($currency !== $listing->currencyCode) {
                throw ListingException::because('site_currency_mismatch', ['site' => $channel->name, 'currency' => $currency]);
            }

            // One product link currently has one destination; it cannot cover additional store countries.
            if (! $destination || array_values(array_unique($countries)) !== [$destination]) {
                throw ListingException::because('site_destination_mismatch', ['site' => $channel->name, 'country' => $listing->shipToCountry]);
            }
        }
    }
}
