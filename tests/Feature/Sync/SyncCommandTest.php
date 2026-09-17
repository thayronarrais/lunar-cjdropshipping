<?php

declare(strict_types=1);

namespace Thayron\LunarCjDropshipping\Tests\Feature\Sync;

use Illuminate\Support\Facades\Queue;
use Lunar\Models\Product;
use Thayron\LunarCjDropshipping\Enums\PriceRounding;
use Thayron\LunarCjDropshipping\Jobs\SyncProductJob;
use Thayron\LunarCjDropshipping\Models\ProductLink;
use Thayron\LunarCjDropshipping\Tests\Support\CreatesLunarBaseline;
use Thayron\LunarCjDropshipping\Tests\TestCase;

final class SyncCommandTest extends TestCase
{
    use CreatesLunarBaseline;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->createLunarBaseline();
    }

    public function test_dispatches_only_stale_links_by_default(): void
    {
        $stale = $this->link('p-1', now()->subHours(7));
        $never = $this->link('p-2', null);
        $this->link('p-3', now()->subHour());

        $this->artisan('cj:sync')->expectsOutput('Dispatched 2 sync job(s).')->assertSuccessful();

        Queue::assertPushed(SyncProductJob::class, 2);
        Queue::assertPushed(SyncProductJob::class, fn (SyncProductJob $job) => $job->link->is($stale));
        Queue::assertPushed(SyncProductJob::class, fn (SyncProductJob $job) => $job->link->is($never));
    }

    public function test_dry_run_preserves_selection_without_dispatching_or_changing_links(): void
    {
        $this->freezeTime();
        $this->link('p-1', now()->subHours(7));
        $this->link('p-2', null);
        $this->link('p-3', now());
        $trashed = $this->link('p-4', null);
        $trashed->product->delete();
        $before = ProductLink::query()->get()->map->getAttributes()->all();
        Queue::fake();

        $this->artisan('cj:sync --dry-run')->expectsOutput('Would dispatch 2 sync job(s); no jobs dispatched.')->assertSuccessful();
        $this->artisan('cj:sync --all --dry-run')->expectsOutput('Would dispatch 3 sync job(s); no jobs dispatched.')->assertSuccessful();
        $this->artisan('cj:sync --product=p-3 --dry-run')->expectsOutput('Would dispatch 1 sync job(s); no jobs dispatched.')->assertSuccessful();
        $this->artisan('cj:sync --product=missing --dry-run')->expectsOutput('Would dispatch 0 sync job(s); no jobs dispatched.')->assertSuccessful();

        Queue::assertNothingPushed();
        $this->assertSame($before, ProductLink::query()->get()->map->getAttributes()->all());
    }

    public function test_invalid_freshness_configuration_fails_without_dispatching(): void
    {
        $this->link('p-1', null);
        config(['lunar-cjdropshipping.sync.stale_after_hours' => 0]);
        Queue::fake();
        $this->artisan('cj:sync')->assertFailed();
        $this->artisan('cj:sync --dry-run')->assertFailed();
        Queue::assertNothingPushed();
    }

    public function test_all_option_dispatches_every_link(): void
    {
        $this->link('p-1', now());
        $this->link('p-2', now());

        $this->artisan('cj:sync --all')->expectsOutput('Dispatched 2 sync job(s).')->assertSuccessful();
    }

    public function test_product_option_dispatches_a_single_link(): void
    {
        $this->link('p-1', now());
        $target = $this->link('p-2', now());

        $this->artisan('cj:sync --product=p-2')->expectsOutput('Dispatched 1 sync job(s).')->assertSuccessful();

        Queue::assertPushed(SyncProductJob::class, fn (SyncProductJob $job) => $job->link->is($target));
    }

    public function test_skips_links_whose_lunar_product_is_soft_deleted(): void
    {
        $kept = $this->link('p-1', null);
        $trashed = $this->link('p-2', null);
        $trashed->product->delete();

        $this->artisan('cj:sync --all')->expectsOutput('Dispatched 1 sync job(s).')->assertSuccessful();

        Queue::assertPushed(SyncProductJob::class, fn (SyncProductJob $job) => $job->link->is($kept));
        Queue::assertNotPushed(SyncProductJob::class, fn (SyncProductJob $job) => $job->link->is($trashed));
    }

    private function link(string $cjProductId, ?\DateTimeInterface $lastSyncedAt): ProductLink
    {
        return ProductLink::create([
            'cj_product_id' => $cjProductId,
            'lunar_product_id' => Product::factory()->create(['product_type_id' => $this->productType->id])->id,
            'markup_percent' => '0',
            'rounding' => PriceRounding::None,
            'new_cj_variant_ids' => [],
            'last_synced_at' => $lastSyncedAt,
        ]);
    }
}
