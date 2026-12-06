<?php

declare(strict_types=1);

namespace Thayron\LunarCjDropshipping\Jobs;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Thayron\CjDropshipping\CjClient;
use Thayron\CjDropshipping\Exceptions\NotFoundException;
use Thayron\CjDropshipping\Exceptions\QuotaExceededException;
use Thayron\CjDropshipping\Exceptions\RateLimitException;
use Thayron\CjDropshipping\Exceptions\ServerException;
use Thayron\CjDropshipping\Exceptions\TransportException;
use Thayron\LunarCjDropshipping\Actions\ImportProduct;
use Thayron\LunarCjDropshipping\Enums\CandidateStatus;
use Thayron\LunarCjDropshipping\Models\Candidate;
use Thayron\LunarCjDropshipping\Support\CjLog;
use Thayron\LunarCjDropshipping\Support\QuotaDelay;
use Thayron\LunarCjDropshipping\Support\Throttle;
use Throwable;

final class ImportProductJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $maxExceptions = 3;

    public int $timeout = 600;

    public int $uniqueFor = 90000;

    /** @var list<int> */
    public array $backoff = [60, 300];

    public function __construct(public Candidate $candidate)
    {
        $this->onQueue((string) config('lunar-cjdropshipping.queue'));
    }

    public function uniqueId(): string
    {
        return 'cj-import-'.$this->candidate->cj_product_id;
    }

    /**
     * Quota releases do not consume attempts; only real exceptions are capped by $maxExceptions.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addHours(48);
    }

    public function failed(Throwable $exception): void
    {
        $candidate = Candidate::query()->find($this->candidate->getKey());

        if ($candidate !== null) {
            $this->markFailed($candidate, $exception->getMessage());
        }
    }

    public function handle(ImportProduct $import, CjClient $cj, Throttle $throttle): void
    {
        $candidate = $this->candidate;

        try {
            $result = $import->handle($candidate);
        } catch (QuotaExceededException) {
            $candidate->forceFill(['status' => CandidateStatus::Approved])->save();
            $this->release(QuotaDelay::seconds());

            return;
        } catch (NotFoundException) {
            $this->markFailed($candidate, 'Product is no longer available on CJdropshipping.');

            return;
        } catch (RateLimitException|ServerException|TransportException $exception) {
            $this->markFailed($candidate, $exception->getMessage());

            throw $exception;
        } catch (Throwable $exception) {
            $this->markFailed($candidate, $exception->getMessage());
            CjLog::channel()->error('CJ import failed', ['cj_product_id' => $candidate->cj_product_id, 'exception' => $exception]);

            return;
        }

        if ($result->imageUrls !== []) {
            ImportProductImagesJob::dispatch($result->link, $result->imageUrls, $result->variantImageUrls);
        }

        try {
            $throttle->wait();
            $cj->webhooks()->subscribeProducts([$result->link->cj_product_id]);
        } catch (Throwable $exception) {
            CjLog::channel()->warning('CJ webhook subscription failed', ['cj_product_id' => $result->link->cj_product_id, 'message' => $exception->getMessage()]);
        }

        try {
            $throttle->wait();
            $cj->products()->addToMyProducts($result->link->cj_product_id);
        } catch (Throwable $exception) {
            CjLog::channel()->warning('CJ add to My Products failed', ['cj_product_id' => $result->link->cj_product_id, 'message' => $exception->getMessage()]);
        }
    }

    private function markFailed(Candidate $candidate, string $message): void
    {
        $candidate->forceFill(['status' => CandidateStatus::Failed, 'error' => $message])->save();
    }
}
