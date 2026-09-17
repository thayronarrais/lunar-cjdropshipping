<?php

declare(strict_types=1);

namespace Thayron\LunarCjDropshipping\Tests\Feature\Logistics;

use Illuminate\Support\Facades\Cache;
use Mockery;
use Thayron\CjDropshipping\CjClient;
use Thayron\CjDropshipping\Exceptions\RateLimitException;
use Thayron\CjDropshipping\Http\Sleeper;
use Thayron\LunarCjDropshipping\Logistics\FreightQuoter;
use Thayron\LunarCjDropshipping\Support\Throttle;
use Thayron\LunarCjDropshipping\Tests\Support\FakeCj;
use Thayron\LunarCjDropshipping\Tests\TestCase;

final class FreightQuoterTest extends TestCase
{
    private FakeCj $cj;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cj = FakeCj::install($this->app);
    }

    public function test_equal_weight_variants_keep_their_own_shipping_prices_and_methods(): void
    {
        $this->cj
            ->success([
                ['logisticName' => 'CJPacket Ordinary', 'logisticPrice' => 5.43, 'logisticAging' => '7-12'],
                ['logisticName' => 'USPS+', 'logisticPrice' => 9.10, 'logisticAging' => '4-8'],
            ])
            ->success([
                ['logisticName' => 'CJPacket Ordinary', 'logisticPrice' => '2.10', 'logisticAging' => '7-12'],
            ])
            ->success([
                ['logisticName' => 'CJPacket Ordinary', 'logisticPrice' => '6.25', 'logisticAging' => '7-12'],
            ]);

        $quote = app(FreightQuoter::class)->quote('p-100', 'CN', 'GB', ['v-1' => '1580', 'v-2' => '120', 'v-3' => '1580']);

        $this->assertSame(['logistic/freightCalculate', 'logistic/freightCalculate', 'logistic/freightCalculate'], $this->cj->paths());
        $this->assertSame(['startCountryCode' => 'CN', 'endCountryCode' => 'GB', 'products' => [['vid' => 'v-1', 'quantity' => 1]]], $this->cj->jsonAt(0));
        $this->assertSame(['startCountryCode' => 'CN', 'endCountryCode' => 'GB', 'products' => [['vid' => 'v-2', 'quantity' => 1]]], $this->cj->jsonAt(1));
        $this->assertSame(['startCountryCode' => 'CN', 'endCountryCode' => 'GB', 'products' => [['vid' => 'v-3', 'quantity' => 1]]], $this->cj->jsonAt(2));

        $this->assertSame('5.43', $quote['v-1']['CJPacket Ordinary']->priceUsd);
        $this->assertSame('6.25', $quote['v-3']['CJPacket Ordinary']->priceUsd);
        $this->assertSame('2.10', $quote['v-2']['CJPacket Ordinary']->priceUsd);
        $this->assertArrayNotHasKey('USPS+', $quote['v-2']);

        $this->assertSame(['CJPacket Ordinary'], FreightQuoter::commonMethods($quote, ['v-1', 'v-2']));
        $this->assertSame(['CJPacket Ordinary'], FreightQuoter::commonMethods($quote, ['v-1', 'v-3']));
        $this->assertSame([], FreightQuoter::commonMethods($quote, []));
    }

    public function test_caches_quotes(): void
    {
        $this->cj->success([['logisticName' => 'CJPacket Ordinary', 'logisticPrice' => 5.43, 'logisticAging' => '7-12']]);

        app(FreightQuoter::class)->quote('p-100', 'CN', 'GB', ['v-1' => '1580']);
        $again = app(FreightQuoter::class)->quote('p-100', 'CN', 'GB', ['v-1' => '1580']);

        $this->assertCount(1, $this->cj->requests());
        $this->assertSame('5.43', $again['v-1']['CJPacket Ordinary']->priceUsd);
    }

    public function test_rate_limited_freight_is_retried_once_after_waiting_and_then_cached(): void
    {
        config(['cjdropshipping.max_retries' => 0]);
        $sleeper = Mockery::mock(Sleeper::class);
        $sleeper->shouldReceive('sleep')->once()->with(2000);
        $quoter = new FreightQuoter(app(CjClient::class), app(Throttle::class), $sleeper);
        $this->cj->error(1600200, 'QPS limit')->success([['logisticName' => 'Route A', 'logisticPrice' => '6.25']]);

        $quote = $quoter->quote('p-100', 'CN', 'GB', ['v-1' => '120']);
        $again = $quoter->quote('p-100', 'CN', 'GB', ['v-1' => '120']);

        $this->assertCount(2, $this->cj->requests());
        $this->assertSame($this->cj->jsonAt(0), $this->cj->jsonAt(1));
        $this->assertSame('6.25', $quote['v-1']['Route A']->priceUsd);
        $this->assertSame('6.25', $again['v-1']['Route A']->priceUsd);
        $this->assertSame(['logistic/freightCalculate', 'logistic/freightCalculate'], $this->cj->paths());
    }

    public function test_repeated_rate_limit_stops_after_one_retry_and_does_not_cache_failure(): void
    {
        config(['cjdropshipping.max_retries' => 0]);
        $sleeper = Mockery::mock(Sleeper::class);
        $sleeper->shouldReceive('sleep')->once()->with(2000);
        $quoter = new FreightQuoter(app(CjClient::class), app(Throttle::class), $sleeper);
        $this->cj->error(1600200, 'QPS limit')->error(1600200, 'QPS limit');

        try {
            $quoter->quote('p-100', 'CN', 'GB', ['v-1' => '120']);
            $this->fail('Repeated rate limits must remain a failed quote.');
        } catch (RateLimitException) {
            $this->assertCount(2, $this->cj->requests());
        }

        $this->cj->success([['logisticName' => 'Route A', 'logisticPrice' => '6.25']]);
        $quote = $quoter->quote('p-100', 'CN', 'GB', ['v-1' => '120']);
        $this->assertCount(3, $this->cj->requests());
        $this->assertSame('6.25', $quote['v-1']['Route A']->priceUsd);
    }

    public function test_missing_weights_do_not_copy_an_unavailable_variants_response(): void
    {
        $this->cj->success([])->success([['logisticName' => 'Route A', 'logisticPrice' => '6.25']]);

        $quote = app(FreightQuoter::class)->quote('p-100', 'CN', 'GB', ['v-1' => null, 'v-2' => null]);

        $this->assertSame([], $quote['v-1']);
        $this->assertSame('6.25', $quote['v-2']['Route A']->priceUsd);
        $this->assertSame([], FreightQuoter::commonMethods($quote, ['v-1', 'v-2']));
        $this->assertCount(2, $this->cj->requests());
    }

    public function test_expanding_the_variant_selection_reuses_only_each_variants_own_cached_quote(): void
    {
        $this->cj->success([['logisticName' => 'Route A', 'logisticPrice' => '5.43']])
            ->success([['logisticName' => 'Route A', 'logisticPrice' => '6.25']]);
        $quoter = app(FreightQuoter::class);
        $quoter->quote('p-100', 'CN', 'GB', ['v-1' => '120']);

        $quote = $quoter->quote('p-100', 'CN', 'GB', ['v-1' => '120', 'v-2' => '120']);

        $this->assertCount(2, $this->cj->requests());
        $this->assertSame('v-2', $this->cj->jsonAt(1)['products'][0]['vid']);
        $this->assertSame('5.43', $quote['v-1']['Route A']->priceUsd);
        $this->assertSame('6.25', $quote['v-2']['Route A']->priceUsd);
    }

    public function test_ignores_old_weight_grouped_cached_quotes(): void
    {
        $weights = ['v-1' => '120'];
        $oldKey = 'lunar-cjdropshipping.freight.'.md5((string) json_encode(['p-100', 'CN', 'GB', $weights]));
        Cache::put($oldKey, ['v-1' => []], 600);
        $this->cj->success([['logisticName' => 'Route A', 'logisticPrice' => '6.25']]);

        $quote = app(FreightQuoter::class)->quote('p-100', 'CN', 'GB', $weights);

        $this->assertCount(1, $this->cj->requests());
        $this->assertSame('6.25', $quote['v-1']['Route A']->priceUsd);
    }
}
