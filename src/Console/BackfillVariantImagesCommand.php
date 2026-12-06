<?php

declare(strict_types=1);

namespace Thayron\LunarCjDropshipping\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Thayron\CjDropshipping\CjClient;
use Thayron\LunarCjDropshipping\Actions\ImportProductImages;
use Thayron\LunarCjDropshipping\Models\ProductLink;
use Thayron\LunarCjDropshipping\Support\Throttle;
use Throwable;

final class BackfillVariantImagesCommand extends Command
{
    protected $signature = 'cj:backfill-variant-images
        {--product= : Only this CJ product id}
        {--all : Process every linked product}
        {--dry-run : Count linked products without contacting CJ or changing images}';

    protected $description = 'Associate CJ variant photos with already imported Lunar variants';

    public function handle(CjClient $cj, Throttle $throttle, ImportProductImages $images): int
    {
        $productId = $this->option('product');
        if ((! is_string($productId) || $productId === '') && ! $this->option('all')) {
            $this->error('Specify --product=<CJ product id> or --all.');

            return self::FAILURE;
        }

        $query = ProductLink::query()->whereHas('product')->whereHas('variantLinks');
        if (is_string($productId) && $productId !== '') {
            $query->where('cj_product_id', $productId);
        }

        if ($this->option('dry-run')) {
            $this->info('Would inspect '.$query->count().' linked product(s); no CJ requests or image changes made.');

            return self::SUCCESS;
        }

        $linked = 0;
        $failed = 0;
        $query->chunkById(50, function (Collection $links) use ($cj, $throttle, $images, &$linked, &$failed): void {
            foreach ($links as $link) {
                try {
                    $variantLinks = $link->variantLinks()->with('variant.images')->get()
                        ->filter(fn ($variantLink) => $variantLink->variant && $variantLink->variant->images->isEmpty())
                        ->keyBy('cj_variant_id');
                    if ($variantLinks->isEmpty()) {
                        continue;
                    }

                    $throttle->wait();
                    $cjProduct = $cj->products()->find($link->cj_product_id);
                    $variantImageUrls = [];
                    foreach ($cjProduct->variants as $cjVariant) {
                        if ($variantLinks->has($cjVariant->id) && filled($cjVariant->image)) {
                            $variantImageUrls[$cjVariant->id] = $cjVariant->image;
                        }
                    }

                    if ($variantImageUrls === []) {
                        continue;
                    }

                    $errors = $images->handle($link, array_values(array_unique($variantImageUrls)), $variantImageUrls, recordFailures: false);
                    $linked += $variantLinks->filter(fn ($variantLink) => $variantLink->variant->images()->exists())->count();
                    if ($errors !== []) {
                        $failed++;
                        $this->warn("{$link->cj_product_id}: ".implode('; ', $errors));
                    }
                } catch (Throwable $exception) {
                    $failed++;
                    $this->warn("{$link->cj_product_id}: {$exception->getMessage()}");
                }
            }
        });

        $this->info("Associated {$linked} variant image(s); {$failed} product(s) need review.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
