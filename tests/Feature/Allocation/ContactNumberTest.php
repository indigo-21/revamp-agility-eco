<?php

namespace Tests\Feature\Allocation;

use App\Services\JobService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsAllocation;
use Tests\TestCase;

class ContactNumberTest extends TestCase
{
    use BuildsAllocation, RefreshDatabase;

    private const BOOKABLE = 25;

    private const INVALID_CONTACT = 11;

    public static function acceptedNumbers(): array
    {
        return [
            'mobile with 0' => ['07123456789', '07123456789'],
            'London with 0' => ['02079460000', '02079460000'],
            '10 digit 01 with 0' => ['0123456789', '0123456789'],
            '03 with 0' => ['03001234567', '03001234567'],
            '08 with 0' => ['0800123456', '0800123456'],
            'mobile without 0' => ['7123456789', '07123456789'],
            'landline without 0' => ['2079460000', '02079460000'],
            'international 44' => ['447123456789', '447123456789'],
        ];
    }

    #[DataProvider('acceptedNumbers')]
    public function test_every_measure_accepts_the_number(string $typed, string $stored): void
    {
        $this->storeTwoMeasures($typed);

        $this->assertSame([self::BOOKABLE, self::BOOKABLE], $this->jobStatuses());
        $this->assertSame([$stored, $stored], $this->storedNumbers());
    }

    public static function rejectedNumbers(): array
    {
        return [
            'only a 0' => ['0'],
            'unknown prefix 04' => ['04123456789'],
            'unknown prefix 05' => ['05123456789'],
            'too short with 0' => ['071234567'],
            'too long with 0' => ['071234567890'],
            'too short without 0' => ['71234567'],
            'unknown first digit' => ['5123456789'],
        ];
    }

    #[DataProvider('rejectedNumbers')]
    public function test_an_invalid_number_is_still_rejected(string $typed): void
    {
        $this->storeTwoMeasures($typed);

        $this->assertSame([self::INVALID_CONTACT, self::INVALID_CONTACT], $this->jobStatuses());
    }

    private function storeTwoMeasures(string $number): void
    {
        $this->makeAllocatableInspector();

        app(JobService::class)->store($this->makeAllocationRequest([
            'customer_primary_tel' => $number,
            'measures' => [
                ['job_suffix' => '01', 'umr' => 'UMR-A', 'measure_cat' => 'LOFT', 'info' => null],
                ['job_suffix' => '02', 'umr' => 'UMR-B', 'measure_cat' => 'LOFT', 'info' => null],
            ],
        ]));
    }

    private function jobStatuses(): array
    {
        return DB::table('jobs')->orderBy('id')->pluck('job_status_id')->map(fn ($id) => (int) $id)->all();
    }

    private function storedNumbers(): array
    {
        return DB::table('customers')->orderBy('id')->pluck('customer_primary_tel')->all();
    }
}
