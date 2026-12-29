<?php

namespace Tests\Unit;

use App\Livewire\Services\ServiceTable;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ServiceTableSearchTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->string('consecutive');
            $table->softDeletes();
        });
        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('service_id');
            $table->softDeletes();
        });
        Schema::create('reference_types', function (Blueprint $table) {
            $table->id();
            $table->string('reference_type_code');
        });
        Schema::create('order_references', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('reference_type_id');
            $table->string('order_reference_value');
            $table->softDeletes();
        });

        DB::table('services')->insert([
            ['id' => 1, 'consecutive' => 'N3594432', 'deleted_at' => null],
            ['id' => 2, 'consecutive' => 'N3524514', 'deleted_at' => null],
            ['id' => 3, 'consecutive' => 'N-DELETED', 'deleted_at' => '2026-10-01'],
        ]);
        DB::table('purchase_orders')->insert([
            ['id' => 1, 'service_id' => 1, 'deleted_at' => null],
            ['id' => 2, 'service_id' => 1, 'deleted_at' => null],
            ['id' => 3, 'service_id' => 2, 'deleted_at' => null],
            ['id' => 4, 'service_id' => 1, 'deleted_at' => '2026-10-01'],
            ['id' => 5, 'service_id' => 3, 'deleted_at' => null],
        ]);
        DB::table('reference_types')->insert([
            ['id' => 1, 'reference_type_code' => 'COI'],
            ['id' => 2, 'reference_type_code' => 'AGW'],
            ['id' => 3, 'reference_type_code' => 'ACD'],
        ]);
        foreach ([
            [1, 1, 'FN226786P125/ORDER-SUFFIX', null],
            [2, 1, 'FN226786P132', null],
            [1, 2, 'CRITICAL/CON-001', null],
            [2, 2, 'STANDARD/CON-002', null],
            [3, 1, 'OTHER-ORDER', null],
            [1, 3, 'UNRELATED', null],
            [4, 1, 'DELETED-ORDER', null],
            [1, 1, 'DELETED-REFERENCE', '2026-10-01'],
            [5, 1, 'DELETED-SERVICE-ORDER', null],
        ] as [$orderId, $typeId, $value, $deletedAt]) {
            DB::table('order_references')->insert([
                'purchase_order_id' => $orderId,
                'reference_type_id' => $typeId,
                'order_reference_value' => $value,
                'deleted_at' => $deletedAt,
            ]);
        }
    }

    #[DataProvider('searches')]
    public function test_search_matches_any_order_without_duplicate_services(string $search, array $expected): void
    {
        $component = new ServiceTable;
        $component->search = $search;
        $query = $component->datasource()->select('services.id');

        $this->assertSame($expected, $query->orderBy('id')->pluck('id')->all());
    }

    public function test_search_respects_other_filters_and_does_not_use_powergrid_raw_queries(): void
    {
        $component = new ServiceTable;
        foreach ($component->columns() as $column) {
            $this->assertEmpty($column->rawQueries);
            $this->assertFalse($column->searchable);
        }

        foreach (['N3594432', 'FN226786P125'] as $search) {
            $component->search = $search;
            $this->assertFalse($component->datasource()->select('services.id')->whereKey(2)->exists());
        }
    }

    public function test_order_search_in_trash_only_matches_deleted_services(): void
    {
        $admin = Mockery::mock(User::class)->makePartial();
        $admin->shouldReceive('hasRole')->with('admin')->andReturn(true);
        $this->actingAs($admin);

        $component = new ServiceTable;
        $component->showTrash = true;
        $component->search = 'ORDER';

        $this->assertSame([3], $component->datasource()->select('services.id')->pluck('id')->all());
    }

    public static function searches(): array
    {
        return [
            'consecutive' => ['N3594432', [1]],
            'first order' => ['FN226786P125', [1]],
            'second order' => ['FN226786P132', [1]],
            'partial orders once' => ['fn226786', [1]],
            'first consolidated' => ['CON-001', [1]],
            'second consolidated' => ['con-002', [1]],
            'other service' => ['OTHER-ORDER', [2]],
            'priority excluded' => ['CRITICAL', []],
            'order suffix excluded' => ['ORDER-SUFFIX', []],
            'other reference excluded' => ['UNRELATED', []],
            'deleted order excluded' => ['DELETED-ORDER', []],
            'deleted reference excluded' => ['DELETED-REFERENCE', []],
            'deleted service excluded' => ['DELETED-SERVICE-ORDER', []],
        ];
    }

    public function test_origin_and_destination_are_no_longer_searchable(): void
    {
        $columns = collect((new ServiceTable)->columns());

        foreach (['origin_full', 'destination_full'] as $field) {
            $column = $columns->firstWhere('field', $field);
            $this->assertFalse($column->searchable);
            $this->assertSame([], $column->rawQueries);
        }
    }
}
