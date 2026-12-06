<?php

declare(strict_types=1);

namespace Thayron\LunarCjDropshipping\Tests\Feature\Catalog;

use Thayron\LunarCjDropshipping\Actions\AddCandidateFromLink;
use Thayron\LunarCjDropshipping\Enums\CandidateSource;
use Thayron\LunarCjDropshipping\Enums\CandidateStatus;
use Thayron\LunarCjDropshipping\Models\Candidate;
use Thayron\LunarCjDropshipping\Tests\Support\FakeCj;
use Thayron\LunarCjDropshipping\Tests\TestCase;

final class AddCandidateFromLinkTest extends TestCase
{
    private FakeCj $cj;

    protected function setUp(): void
    {
        parent::setUp();

        $this->cj = FakeCj::install($this->app);
    }

    public function test_adds_a_product_from_a_cj_url(): void
    {
        $this->cj->fixture('product-detail');

        $candidate = app(AddCandidateFromLink::class)->handle(
            'https://cjdropshipping.com/product/magnetic-phone-case-p-p-100.html',
        );

        $this->assertNotNull($candidate);
        $this->assertSame('p-100', $candidate->cj_product_id);
        $this->assertSame(CandidateSource::Catalog, $candidate->source);
        $this->assertSame(CandidateStatus::Pending, $candidate->status);
        $this->assertSame('Magnetic Phone Case', $candidate->name);
        $this->assertSame(['product/query'], $this->cj->paths());
    }

    public function test_does_not_add_a_product_twice(): void
    {
        Candidate::create([
            'cj_product_id' => 'p-100',
            'name' => 'Existing product',
            'status' => CandidateStatus::Pending,
            'payload' => [],
            'discovered_at' => now(),
        ]);

        $candidate = app(AddCandidateFromLink::class)->handle(
            'https://cjdropshipping.com/product/magnetic-phone-case-p-p-100.html',
        );

        $this->assertNull($candidate);
        $this->assertCount(0, $this->cj->requests());
    }
}
