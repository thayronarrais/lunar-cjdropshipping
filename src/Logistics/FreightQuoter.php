<?php

declare(strict_types=1);

namespace Thayron\LunarCjDropshipping\Logistics;

use Illuminate\Support\Facades\Cache;
use Thayron\CjDropshipping\CjClient;
use Thayron\CjDropshipping\Criteria\FreightQuery;
use Thayron\CjDropshipping\Data\FreightOption;
use Thayron\CjDropshipping\Exceptions\RateLimitException;
use Thayron\CjDropshipping\Http\NativeSleeper;
use Thayron\CjDropshipping\Http\Sleeper;
use Thayron\LunarCjDropshipping\Support\Throttle;

/**
 * Shipping quotes per variant. Equal weights do not establish equal logistics or availability.
 */
final class FreightQuoter
{
    public function __construct(
        private readonly CjClient $cj,
        private readonly Throttle $throttle,
        private readonly Sleeper $sleeper = new NativeSleeper,
    ) {}

    /**
     * @param  array<array-key, string|null>  $weightsByVid  vid => weight in grams
     * @return array<array-key, array<string, FreightOption>> vid => method name => option
     */
    public function quote(string $productId, string $from, string $to, array $weightsByVid): array
    {
        $quote = [];
        foreach ($weightsByVid as $vid => $weight) {
            $vid = (string) $vid;
            // Separate namespace avoids reusing results formerly copied between equal-weight variants.
            $key = 'lunar-cjdropshipping.freight.variant.v1.'.md5((string) json_encode([
                $productId, strtoupper($from), strtoupper($to), $vid, $weight,
            ]));
            $quote[$vid] = Cache::remember($key, (int) config('lunar-cjdropshipping.freight.cache_ttl', 21600), function () use ($from, $to, $vid): array {
                $this->throttle->wait();
                $byName = [];

                $query = FreightQuery::make($from, $to)->product($vid);
                try {
                    $options = $this->cj->logistics()->freightCalculate($query);
                } catch (RateLimitException) {
                    // This POST only calculates freight. Never extend this retry to order/payment writes.
                    $this->sleeper->sleep(2000);
                    $this->throttle->wait();
                    $options = $this->cj->logistics()->freightCalculate($query);
                }

                foreach ($options as $option) {
                    $byName[$option->name] = $option;
                }

                return $byName;
            });
        }

        return $quote;
    }

    /**
     * @param  array<array-key, array<string, mixed>>  $quote  vid => method name => anything
     * @param  list<string>  $vids
     * @return list<string>
     */
    public static function commonMethods(array $quote, array $vids): array
    {
        if ($vids === []) {
            return [];
        }

        $methods = null;

        foreach ($vids as $vid) {
            $names = array_map('strval', array_keys($quote[$vid] ?? []));
            $methods = $methods === null ? $names : array_values(array_filter($methods, fn (string $name): bool => in_array($name, $names, true)));
        }

        return $methods;
    }
}
