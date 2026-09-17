<?php

declare(strict_types=1);

namespace Thayron\LunarCjDropshipping\Tests\Filament;

use Filament\Facades\Filament;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Lunar\Admin\Models\Staff;
use Lunar\Models\Channel;
use Lunar\Models\Country;
use Lunar\Models\Currency;
use Mockery;
use Thayron\CjDropshipping\Http\Sleeper;
use Thayron\LunarCjDropshipping\Enums\CandidateSource;
use Thayron\LunarCjDropshipping\Enums\CandidateStatus;
use Thayron\LunarCjDropshipping\Filament\Resources\CandidateResource;
use Thayron\LunarCjDropshipping\Filament\Resources\CandidateResource\Pages\ConfirmListing;
use Thayron\LunarCjDropshipping\Jobs\ImportProductJob;
use Thayron\LunarCjDropshipping\Models\Candidate;
use Thayron\LunarCjDropshipping\Tests\FilamentTestCase;
use Thayron\LunarCjDropshipping\Tests\Support\CreatesLunarBaseline;
use Thayron\LunarCjDropshipping\Tests\Support\CreatesVatZone;
use Thayron\LunarCjDropshipping\Tests\Support\FakeCj;

final class ConfirmListingPageTest extends FilamentTestCase
{
    use CreatesLunarBaseline;
    use CreatesVatZone;

    private FakeCj $cj;

    private Candidate $candidate;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        $this->createLunarBaseline();
        $this->actingAsStaff();
        Country::factory()->create(['name' => 'United Kingdom', 'iso2' => 'GB', 'iso3' => 'GBR']);
        Country::factory()->create(['name' => 'China', 'iso2' => 'CN', 'iso3' => 'CHN']);
        $this->cj = FakeCj::install($this->app);
        $this->candidate = Candidate::create([
            'cj_product_id' => 'p-100', 'source' => CandidateSource::Catalog, 'name' => 'Magnetic Phone Case',
            'status' => CandidateStatus::Pending, 'payload' => [], 'discovered_at' => now(),
        ]);
    }

    public function test_quotes_shipping_recommends_prices_and_lists_the_product(): void
    {
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');
        $tweed = Channel::factory()->create(['default' => false, 'handle' => 'tweed', 'name' => 'Paws & Tweed']);

        $page = Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()])
            ->assertSet('variants.0.vid', 'v-1')
            ->assertSet('variants.0.cost_usd', '10.00')
            ->assertSet('variants.1.cost_usd', '8.13')
            ->assertFormSet(['name' => 'Magnetic Phone Case', 'currency_code' => 'EUR', 'channel_ids' => [$this->channel->id]]);

        $this->cj
            ->success([['logisticName' => 'CJPacket Ordinary', 'logisticPrice' => '5.43', 'logisticAging' => '7-12']])
            ->success([['logisticName' => 'CJPacket Ordinary', 'logisticPrice' => '2.10', 'logisticAging' => '7-12']]);

        $page
            ->fillForm([
                'name' => 'Magnetic Case',
                'ship_from_country' => 'CN',
                'ship_to_country' => 'GB',
                'currency_code' => 'GBP',
                'markup_percent' => '100',
                'rounding' => 'ends_99',
                'channel_ids' => [$tweed->id],
            ])
            ->call('quoteShipping')
            ->assertFormSet(['shipping_method' => 'CJPacket Ordinary'])
            ->assertSet('variants.0.methods.CJPacket Ordinary.price_usd', '5.43')
            ->call('recommendPrices')
            ->assertSet('variants.0.price', '24.99')
            ->assertSet('variants.1.price', '16.99')
            ->set('variants.1.selected', false)
            ->call('listNow')
            ->assertHasNoFormErrors()
            ->assertRedirect(CandidateResource::getUrl('index'));

        $candidate = $this->candidate->fresh();
        $this->assertSame(CandidateStatus::Approved, $candidate->status);
        $this->assertSame('Magnetic Case', $candidate->listing['name']);
        $this->assertSame('GB', $candidate->listing['ship_to_country']);
        $this->assertSame([$tweed->id], $candidate->listing['channel_ids']);
        $this->assertSame(['vid' => 'v-1', 'selected' => true, 'cost_usd' => '10.00', 'shipping_cost_usd' => '5.43', 'price' => '24.99'], $candidate->listing['variants'][0]);
        $this->assertFalse($candidate->listing['variants'][1]['selected']);
        Queue::assertPushed(ImportProductJob::class);
    }

    public function test_changing_currency_clears_typed_prices(): void
    {
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');

        Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()])
            ->fillForm(['currency_code' => 'GBP'])
            ->set('variants.0.price', '24.99')
            ->set('variants.1.price', '16.99')
            ->set('data.currency_code', 'EUR')
            ->assertSet('variants.0.price', null)
            ->assertSet('variants.1.price', null)
            ->assertNotified(__('lunar-cjdropshipping::admin.listing.prices_cleared'));
    }

    public function test_saves_an_incomplete_draft_and_restores_it_without_importing_or_reusing_freight(): void
    {
        Queue::fake();
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');
        $page = Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()]);
        $this->cj->success([['logisticName' => 'CJPacket Ordinary', 'logisticPrice' => '5.43', 'logisticAging' => '7-12']])
            ->success([['logisticName' => 'CJPacket Ordinary', 'logisticPrice' => '2.10', 'logisticAging' => '7-12']]);

        $page->fillForm(['name' => 'Draft case', 'description' => 'Reviewed case description.', 'currency_code' => 'GBP', 'ship_to_country' => 'GB'])
            ->call('quoteShipping')
            ->set('variants.1.selected', false)
            ->call('saveDraft')
            ->assertHasNoErrors();

        $candidate = $this->candidate->fresh();
        $this->assertSame(CandidateStatus::Pending, $candidate->status);
        $this->assertSame('Draft case', $candidate->listing['name']);
        $this->assertSame('Reviewed case description.', $candidate->listing['description']);
        $this->assertNull($candidate->listing['variants'][0]['price']);
        $this->assertSame('5.43', $candidate->listing['variants'][0]['shipping_cost_usd']);
        $this->assertFalse($candidate->listing['variants'][1]['selected']);
        $this->assertCount(4, $this->cj->requests());
        Queue::assertNothingPushed();

        $this->cj->fixture('product-detail')->fixture('stock-by-pid');
        Livewire::test(ConfirmListing::class, ['record' => $candidate->getRouteKey()])
            ->assertFormSet(['name' => 'Draft case', 'description' => 'Reviewed case description.', 'currency_code' => 'GBP', 'ship_to_country' => 'GB', 'shipping_method' => null])
            ->assertSet('variants.1.selected', false)
            ->assertSet('variants.0.methods', []);

        $page->fillForm(['name' => 'Revised draft'])->call('saveDraft');

        $this->assertSame('Revised draft', $this->candidate->fresh()->listing['name']);
    }

    public function test_draft_save_refuses_to_overwrite_changes_from_another_page(): void
    {
        Queue::fake();
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');
        $page = Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()]);
        $this->candidate->forceFill(['listing' => ['name' => 'Another page draft']])->save();

        $page->fillForm(['name' => 'Old page draft'])->call('saveDraft')
            ->assertNotified(__('lunar-cjdropshipping::admin.listing.draft_conflict'));

        $this->assertSame(['name' => 'Another page draft'], $this->candidate->fresh()->listing);
        $this->assertSame(CandidateStatus::Pending, $this->candidate->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_draft_save_refuses_a_candidate_approved_after_the_page_was_opened(): void
    {
        Queue::fake();
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');
        $page = Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()]);
        $this->candidate->forceFill(['status' => CandidateStatus::Approved])->save();

        $page->call('saveDraft')->assertNotified(__('lunar-cjdropshipping::admin.listing.errors.not_confirmable'));

        $this->assertNull($this->candidate->fresh()->listing);
        $this->assertSame(CandidateStatus::Approved, $this->candidate->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_draft_save_rechecks_permission_when_the_action_is_called(): void
    {
        Queue::fake();
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');
        $page = Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()]);
        $this->actingAs(Staff::factory()->create(['admin' => false]), 'staff');

        $page->call('saveDraft')->assertForbidden();

        $this->assertNull($this->candidate->fresh()->listing);
        Queue::assertNothingPushed();
    }

    public function test_bulk_adjusts_selected_prices(): void
    {
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');

        Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()])
            ->fillForm(['currency_code' => 'GBP'])
            ->set('variants.0.price', '20.00')
            ->set('variants.1.price', '10.00')
            ->set('variants.1.selected', false)
            ->set('bulkMode', 'percent')
            ->set('bulkValue', '10')
            ->call('applyBulk')
            ->assertSet('variants.0.price', '22.00')
            ->assertSet('variants.1.price', '10.00')
            ->set('bulkMode', 'amount')
            ->set('bulkValue', '-2.5')
            ->call('applyBulk')
            ->assertSet('variants.0.price', '19.50')
            ->set('bulkMode', 'set')
            ->set('bulkValue', '15')
            ->call('applyBulk')
            ->assertSet('variants.0.price', '15.00');
    }

    public function test_shows_validation_errors_without_losing_prices(): void
    {
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');

        Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()])
            ->fillForm(['ship_from_country' => 'CN', 'ship_to_country' => 'GB', 'currency_code' => 'GBP'])
            ->set('variants.0.price', '20.00')
            ->call('listNow')
            ->assertNotified(__('lunar-cjdropshipping::admin.listing.errors.method_required'))
            ->assertSet('variants.0.price', '20.00');

        $this->assertSame(CandidateStatus::Pending, $this->candidate->fresh()->status);
    }

    public function test_marks_products_removed_from_cj_as_unavailable(): void
    {
        $this->cj->error(1602001, 'Product not found');

        Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()])
            ->assertSee(__('lunar-cjdropshipping::admin.listing.unavailable'));

        $this->assertSame(CandidateStatus::Unavailable, $this->candidate->fresh()->status);
    }

    public function test_no_common_shipping_warns_without_approving_or_importing_the_product(): void
    {
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');
        $page = Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()])
            ->fillForm(['ship_from_country' => 'CN', 'ship_to_country' => 'GB', 'currency_code' => 'GBP'])
            ->set('variants.0.price', '24.99')->set('data.shipping_method', 'Previous method');
        $this->cj->success([['logisticName' => 'Route A', 'logisticPrice' => '5.43']])
            ->success([['logisticName' => 'Route B', 'logisticPrice' => '2.10']]);

        $page->call('quoteShipping')->assertFormSet(['shipping_method' => null])
            ->assertSet('variants.0.price', '24.99')
            ->assertSee(__('lunar-cjdropshipping::admin.listing.no_common_shipping'))
            ->assertNotified(__('lunar-cjdropshipping::admin.listing.no_common_shipping'));

        $this->assertSame(CandidateStatus::Pending, $this->candidate->fresh()->status);
        $this->assertNull($this->candidate->fresh()->listing);
        Queue::assertNotPushed(ImportProductJob::class);
    }

    public function test_failed_quote_removes_old_shipping_and_keeps_a_notice_until_a_successful_quote(): void
    {
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');
        $page = Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()])
            ->fillForm(['ship_from_country' => 'CN', 'ship_to_country' => 'GB', 'currency_code' => 'GBP'])
            ->set('variants.0.price', '24.99')->set('data.shipping_method', 'Old route')
            ->set('variants.0.methods', ['Old route' => ['price_usd' => '1.00', 'aging' => '1-2']]);
        $this->cj->error(1600000, 'Provider fixture failure');

        $page->call('quoteShipping')->assertFormSet(['shipping_method' => null])
            ->assertSet('variants.0.methods', [])->assertSet('variants.0.price', '24.99')
            ->assertSee(__('lunar-cjdropshipping::admin.listing.quote_not_completed'));
        $this->cj->success([['logisticName' => 'Route A', 'logisticPrice' => '5.43']])
            ->success([['logisticName' => 'Route A', 'logisticPrice' => '6.25']]);

        $page->call('quoteShipping')->assertSet('shippingQuoteNotice', null)
            ->assertFormSet(['shipping_method' => 'Route A'])
            ->assertDontSee(__('lunar-cjdropshipping::admin.listing.quote_not_completed'));
        $this->assertSame(CandidateStatus::Pending, $this->candidate->fresh()->status);
        Queue::assertNotPushed(ImportProductJob::class);
    }

    public function test_quota_notice_remains_visible_and_clears_when_the_destination_changes(): void
    {
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');
        $page = Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()])
            ->fillForm(['ship_from_country' => 'CN', 'ship_to_country' => 'GB', 'currency_code' => 'GBP']);
        $this->cj->error(1600201, 'Quota fixture');

        $page->call('quoteShipping')->assertSee('The CJ daily quota is used up.')
            ->assertFormSet(['shipping_method' => null])
            ->set('data.ship_to_country', 'CN')->assertSet('shippingQuoteNotice', null);

        $this->assertSame(CandidateStatus::Pending, $this->candidate->fresh()->status);
        Queue::assertNotPushed(ImportProductJob::class);
    }

    public function test_persistent_rate_limit_has_a_specific_notice_and_does_not_import(): void
    {
        config(['cjdropshipping.max_retries' => 0]);
        $sleeper = Mockery::mock(Sleeper::class);
        $sleeper->shouldReceive('sleep')->once()->with(2000);
        $this->app->instance(Sleeper::class, $sleeper);
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');
        $page = Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()])
            ->fillForm(['ship_from_country' => 'CN', 'ship_to_country' => 'GB', 'currency_code' => 'GBP']);
        $this->cj->error(1600200, 'QPS limit')->error(1600200, 'QPS limit');

        $page->call('quoteShipping')
            ->assertSee(__('lunar-cjdropshipping::admin.listing.quote_rate_limited'))
            ->assertFormSet(['shipping_method' => null])
            ->assertSet('variants.0.methods', []);
        $this->assertSame(CandidateStatus::Pending, $this->candidate->fresh()->status);
        Queue::assertNotPushed(ImportProductJob::class);
    }

    public function test_only_selected_variants_are_quoted(): void
    {
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');
        $page = Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()])
            ->fillForm(['ship_from_country' => 'CN', 'ship_to_country' => 'GB', 'currency_code' => 'GBP'])
            ->set('variants.1.selected', false);
        $this->cj->success([['logisticName' => 'Route A', 'logisticPrice' => '5.43']]);

        $page->call('quoteShipping')->assertFormSet(['shipping_method' => 'Route A'])
            ->assertSet('variants.0.methods.Route A.price_usd', '5.43')
            ->assertSet('variants.1.methods', []);

        $this->assertSame(['vid' => 'v-1', 'quantity' => 1], $this->cj->jsonAt(2)['products'][0]);
        $this->assertCount(3, $this->cj->requests());
        Queue::assertNotPushed(ImportProductJob::class);
    }

    public function test_shipping_method_options_are_limited_to_methods_common_to_selected_variants(): void
    {
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');

        $page = Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()])
            ->fillForm(['ship_from_country' => 'CN', 'ship_to_country' => 'GB', 'currency_code' => 'GBP']);

        $this->cj
            ->success([
                ['logisticName' => 'CJPacket Ordinary', 'logisticPrice' => '5.43', 'logisticAging' => '7-12'],
                ['logisticName' => 'USPS+', 'logisticPrice' => '6.00', 'logisticAging' => '5-9'],
            ])
            ->success([['logisticName' => 'CJPacket Ordinary', 'logisticPrice' => '2.10', 'logisticAging' => '7-12']]);

        $page->call('quoteShipping');

        $options = $page->instance()->methodOptions();
        $this->assertSame(['CJPacket Ordinary'], array_keys($options));
        $this->assertStringContainsString('2.10–5.43', $options['CJPacket Ordinary']);
        $page->assertFormSet(['shipping_method' => 'CJPacket Ordinary']);

        $page->set('variants.1.selected', false);

        $optionsAfterDeselecting = $page->instance()->methodOptions();
        $this->assertContains('USPS+', array_keys($optionsAfterDeselecting));

        $page
            ->set('variants.0.price', '20.00')
            ->set('data.shipping_method', 'USPS+')
            ->call('listNow')
            ->assertHasNoFormErrors();

        $this->assertSame(CandidateStatus::Approved, $this->candidate->fresh()->status);
    }

    public function test_blocks_opening_the_page_for_a_candidate_that_is_not_pending_or_failed(): void
    {
        $this->candidate->forceFill(['status' => CandidateStatus::Approved])->save();

        Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()])
            ->assertSee(__('lunar-cjdropshipping::admin.listing.errors.not_confirmable'));

        $this->assertSame([], $this->cj->requests());
        $this->assertSame(CandidateStatus::Approved, $this->candidate->fresh()->status);
    }

    public function test_forbids_a_staff_user_without_the_permission_before_any_cj_call(): void
    {
        // A CJ "not found" response would otherwise mark the candidate Unavailable as a
        // mount() side effect before the 403 is thrown (see finding F2).
        $this->cj->error(1602001, 'Product not found');

        $staff = Staff::factory()->create(['admin' => false]);
        $this->actingAs($staff, 'staff');
        Filament::setCurrentPanel(Filament::getPanel('lunar'));

        Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()])
            ->assertForbidden();

        $this->assertCount(0, $this->cj->requests());
        $this->assertSame(CandidateStatus::Pending, $this->candidate->fresh()->status);
    }

    public function test_shows_profit_after_destination_vat_and_card_fee(): void
    {
        $this->createVatZone('GB', '20', inclusive: true);
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');
        $page = Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()]);
        $this->cj
            ->success([['logisticName' => 'CJPacket Ordinary', 'logisticPrice' => '5.43', 'logisticAging' => '7-12']])
            ->success([['logisticName' => 'CJPacket Ordinary', 'logisticPrice' => '2.10', 'logisticAging' => '7-12']]);

        $page->fillForm(['ship_from_country' => 'CN', 'ship_to_country' => 'GB', 'currency_code' => 'GBP'])
            ->call('quoteShipping')
            ->set('variants.0.price', '24.99');

        $this->assertSame('8.11', $page->instance()->profitFor(0));
        $this->assertSame('32.44', $page->instance()->marginFor(0));
        $page->assertSee('8.11');
    }

    public function test_flags_variants_whose_shipping_or_rrp_make_them_risky(): void
    {
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');
        $page = Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()]);
        $this->cj
            ->success([['logisticName' => 'CJPacket Ordinary', 'logisticPrice' => '11.00', 'logisticAging' => '7-12']])
            ->success([['logisticName' => 'CJPacket Ordinary', 'logisticPrice' => '2.10', 'logisticAging' => '7-12']]);

        $page->fillForm(['ship_from_country' => 'CN', 'ship_to_country' => 'GB', 'currency_code' => 'GBP'])
            ->call('quoteShipping')
            ->set('variants.0.suggested_usd', '15.00');

        $this->assertSame(['rrp_below_cost', 'shipping_over_product'], $page->instance()->checksFor(0));
        $this->assertSame([], $page->instance()->checksFor(1));
        $page->assertSee(__('lunar-cjdropshipping::admin.listing.checks.shipping_over_product'));
    }

    public function test_warns_when_the_currency_differs_from_a_chosen_site(): void
    {
        Schema::create('storefront_channels', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('channel_id');
            $table->unsignedBigInteger('currency_id')->nullable();
        });
        $tweed = Channel::factory()->create(['name' => 'Paws & Tweed', 'handle' => 'tweed', 'default' => false]);
        DB::table('storefront_channels')->insert(['channel_id' => $tweed->id, 'currency_id' => Currency::query()->where('code', 'GBP')->value('id')]);
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');

        $page = Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()])
            ->fillForm(['currency_code' => 'EUR', 'channel_ids' => [$tweed->id]]);

        $this->assertSame(['Paws & Tweed'], $page->instance()->currencyMismatchSites());
        $page->assertSee(__('lunar-cjdropshipping::admin.listing.currency_mismatch', ['currency' => 'EUR', 'sites' => 'Paws & Tweed']));

        $page->fillForm(['currency_code' => 'GBP']);

        $this->assertSame([], $page->instance()->currencyMismatchSites());
    }

    public function test_no_currency_warning_for_the_default_site_in_the_default_currency(): void
    {
        $this->cj->fixture('product-detail')->fixture('stock-by-pid');

        $page = Livewire::test(ConfirmListing::class, ['record' => $this->candidate->getRouteKey()])
            ->fillForm(['currency_code' => 'EUR', 'channel_ids' => [$this->channel->id]]);

        $this->assertSame([], $page->instance()->currencyMismatchSites());
    }
}
