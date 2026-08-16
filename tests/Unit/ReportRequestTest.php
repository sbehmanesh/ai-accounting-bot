<?php

namespace Tests\Unit;

use App\DTOs\ReportRequest;
use App\Enums\ReportKind;
use PHPUnit\Framework\TestCase;

class ReportRequestTest extends TestCase
{
    public function test_serialization_round_trip_with_limit(): void
    {
        $request = new ReportRequest(
            kind: ReportKind::TransactionList,
            limit: 5,
        );

        $serialized = $request->toArray();

        $this->assertSame(5, $serialized['limit']);
        $this->assertSame('transaction_list', $serialized['kind']);
        $this->assertNull($serialized['period_token']);
    }

    public function test_serialization_round_trip_without_limit(): void
    {
        $request = new ReportRequest(
            kind: ReportKind::TransactionSummary,
        );

        $serialized = $request->toArray();

        $this->assertNull($serialized['limit']);
    }

    public function test_from_validated_array_with_limit(): void
    {
        $reconstructed = ReportRequest::fromValidatedArray([
            'kind' => 'transaction_list',
            'limit' => 10,
            'period_token' => null,
            'from' => '',
            'to' => '',
            'category' => null,
            'category_name' => null,
            'counterparty' => null,
            'amount' => null,
        ]);

        $this->assertSame(ReportKind::TransactionList, $reconstructed->kind);
        $this->assertSame(10, $reconstructed->limit);
    }

    public function test_from_validated_array_without_limit(): void
    {
        $reconstructed = ReportRequest::fromValidatedArray([
            'kind' => 'transaction_list',
            'period_token' => null,
            'from' => '',
            'to' => '',
            'category' => null,
            'category_name' => null,
            'counterparty' => null,
            'amount' => null,
        ]);

        $this->assertNull($reconstructed->limit);
    }
}
