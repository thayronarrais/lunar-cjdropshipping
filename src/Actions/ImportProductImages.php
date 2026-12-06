<?php

declare(strict_types=1);

namespace Thayron\LunarCjDropshipping\Actions;

use Thayron\LunarCjDropshipping\Media\ImageDownloader;
use Thayron\LunarCjDropshipping\Models\ProductLink;
use Thayron\LunarCjDropshipping\Support\MediaCollection;
use Throwable;

final class ImportProductImages
{
    public function __construct(private readonly ImageDownloader $downloader) {}

    /**
     * @param  array<array-key, string>  $urls
     * @param  array<string, string>  $variantImageUrls  CJ variant ID to its image URL
     * @return list<string> failures as "url: message"
     */
    public function handle(ProductLink $link, array $urls, array $variantImageUrls = [], bool $recordFailures = true): array
    {
        $product = $link->product;

        if ($product === null) {
            return [];
        }

        // Force a fresh read: Spatie caches the "media" relation on the model
        // instance, which would hide media added by an earlier call on the
        // same $product object (e.g. a re-run within the same request/test).
        $product->unsetRelation('media');

        $collection = MediaCollection::name();
        $media = $product->getMedia($collection);
        $existing = $media->map(fn ($item) => $item->getCustomProperty('cj_source_url'))->filter()->all();
        $hasPrimary = $media->contains(fn ($item) => (bool) $item->getCustomProperty('primary'));
        $failures = [];

        foreach (array_values(array_unique($urls)) as $url) {
            if (in_array($url, $existing, true)) {
                continue;
            }

            try {
                $path = $this->downloader->download($url);

                $product->addMedia($path)
                    ->withCustomProperties(['cj_source_url' => $url, 'primary' => ! $hasPrimary])
                    ->toMediaCollection($collection);

                $hasPrimary = true;
            } catch (Throwable $exception) {
                $failures[] = "{$url}: {$exception->getMessage()}";
            }
        }

        if ($variantImageUrls !== []) {
            $mediaByUrl = $product->fresh()->getMedia($collection)
                ->keyBy(fn ($item) => $item->getCustomProperty('cj_source_url'));

            foreach ($link->variantLinks()->with('variant')->get() as $variantLink) {
                $url = $variantImageUrls[$variantLink->cj_variant_id] ?? null;
                $variant = $variantLink->variant;
                $image = $url ? $mediaByUrl->get($url) : null;

                if ($variant && $image && ! $variant->images()->exists()) {
                    $variant->images()->attach($image->id, ['primary' => true, 'position' => 1]);
                }
            }
        }

        if ($recordFailures) {
            $link->forceFill(['sync_error' => $failures === [] ? null : 'Image import failed: '.implode('; ', $failures)])->save();
        }

        return $failures;
    }
}
