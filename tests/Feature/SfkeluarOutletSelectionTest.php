<?php

namespace Tests\Feature;

use App\Http\Controllers\SfkeluarController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use ReflectionMethod;
use Tests\TestCase;

class SfkeluarOutletSelectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.driver' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.prefix' => '',
        ]);
        DB::purge('sqlite');

        Schema::create('idsf', function (Blueprint $table) {
            $table->string('idsf')->primary();
            $table->string('idtap');
            $table->string('namasf');
        });

        Schema::create('appsdumais', function (Blueprint $table) {
            $table->unsignedBigInteger('id_outlet');
            $table->string('tap');
        });
    }

    public function test_ds_sales_force_uses_its_own_id_while_regular_sales_force_uses_a_registered_outlet(): void
    {
        DB::table('idsf')->insert([
            ['idsf' => '4001', 'idtap' => 'DUMAI', 'namasf' => 'DS - TEST DIRECT SALES'],
            ['idsf' => 'SF01', 'idtap' => 'DUMAI', 'namasf' => 'TEST SALES FORCE'],
            ['idsf' => '4002', 'idtap' => 'BENGKALIS', 'namasf' => 'DS - OTHER TAP'],
        ]);

        DB::table('appsdumais')->insert([
            ['id_outlet' => 12001, 'tap' => 'DUMAI'],
            ['id_outlet' => 12002, 'tap' => 'BENGKALIS'],
        ]);

        $controller = new SfkeluarController();
        $method = new ReflectionMethod($controller, 'outletSelectionIsValid');
        $method->setAccessible(true);

        $this->assertTrue($method->invoke($controller, 'DUMAI', '4001', '4001'));
        $this->assertFalse($method->invoke($controller, 'DUMAI', '4001', '12001'));
        $this->assertFalse($method->invoke($controller, 'DUMAI', '4002', '4002'));
        $this->assertTrue($method->invoke($controller, 'DUMAI', 'SF01', '12001'));
        $this->assertFalse($method->invoke($controller, 'DUMAI', 'SF01', '12002'));
    }
}
