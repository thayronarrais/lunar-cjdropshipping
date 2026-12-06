<?php

declare(strict_types=1);

namespace Thayron\LunarCjDropshipping\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Thayron\CjDropshipping\CjClient;
use Thayron\LunarCjDropshipping\Enums\CandidateSource;
use Thayron\LunarCjDropshipping\Enums\CandidateStatus;
use Thayron\LunarCjDropshipping\Models\Candidate;
use Thayron\LunarCjDropshipping\Models\ProductLink;
use Thayron\LunarCjDropshipping\Pricing\CostParser;
use Thayron\LunarCjDropshipping\Support\Throttle;

final class AddCandidateFromLink
{
    public function __construct(
        private readonly CjClient $cj,
        private readonly Throttle $throttle,
    ) {}

    /**
     * @throws InvalidArgumentException
     */
    public function handle(string $url): ?Candidate
    {
        $productId = $this->productIdFromUrl($url);

        if (Candidate::query()->where('cj_product_id', $productId)->exists()) {
            return null;
        }

        $this->throttle->wait();
        $product = $this->cj->products()->find($productId);

        $candidate = new Candidate;
        $candidate->fill([
            'cj_product_id' => $product->id,
            'cj_sku' => $product->sku,
            'name' => Str::limit($product->name ?? $product->sku ?? $product->id, 255, ''),
            'image_url' => $product->mainImage,
            'cost_usd' => CostParser::lowest($product->sellPrice),
            'cj_category_id' => $product->categoryId,
            'payload' => $product->raw(),
            'source' => CandidateSource::Catalog,
            'status' => CandidateStatus::Pending,
            'discovered_at' => now(),
        ]);

        $link = ProductLink::query()->whereHas('product')->where('cj_product_id', $product->id)->first();

        if ($link !== null) {
            $candidate->status = CandidateStatus::Imported;
            $candidate->lunar_product_id = $link->lunar_product_id;
        }

        try {
            $candidate->save();
        } catch (UniqueConstraintViolationException) {
            return null;
        }

        return $candidate;
    }

    /**
     * @throws InvalidArgumentException
     */
    public function productIdFromUrl(string $url): string
    {
        $parts = parse_url(trim($url));
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $path = is_array($parts) ? (string) ($parts['path'] ?? '') : '';

        if (! in_array($host, ['cjdropshipping.com', 'www.cjdropshipping.com'], true)
            || ! preg_match('~/product/.+?-p-((?:p-)?[A-Za-z0-9_]+)\.html$~i', $path, $matches)) {
            throw new InvalidArgumentException('Invalid CJ product URL.');
        }

        return $matches[1];
    }
}
