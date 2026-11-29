<?php
namespace Tests\Feature;
use App\Http\Controllers\Sensaciones\ControlCenterController;
use Illuminate\Http\Request;
use Tests\TestCase;

class NexoraControlCenterTest extends TestCase
{
    public function test_missing_schema_is_not_reported_as_zero_usage(): void {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite',config('database.default'));
        $this->assertSame(':memory:',config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
        $data=app(ControlCenterController::class)->show(Request::create('/'))->getData(true);
        $this->assertTrue($data['database_available']);
        $this->assertNull($data['usage']);
        $this->assertNull($data['temporary']);
        $this->assertNull($data['cloud_usage']['deliveries']);
        $this->getJson('/api/v1/sensaciones/studio/cloud-manager/delivery-audit')->assertUnauthorized();
        $this->assertFalse($data['storage']['connection_verified']);
        $this->assertFalse($data['storage']['physical_usage_verified']);
        $this->assertArrayNotHasKey('secret',$data['storage']);
        $this->getJson('/api/v1/sensaciones/studio/control-center')->assertUnauthorized();
    }
    public function test_delivery_inventory_is_bounded_and_does_not_expose_keys(): void {
        $prefix='nexora/customer-deliveries/';
        $rows=[(object)['path'=>$prefix.'a.png','bytes'=>50],(object)['path'=>$prefix.'b.png','bytes'=>40]];
        $objects=[['Key'=>$prefix.'a.png','Size'=>45],['Key'=>$prefix.'c.png','Size'=>20]];
        $report=\App\Http\Controllers\Sensaciones\CloudManagerController::compareDeliveryInventory($rows,$objects,false);
        $this->assertTrue($report['complete']);
        $this->assertSame(65,$report['bytes_seen']);
        $this->assertSame(1,$report['unregistered_candidates']);
        $this->assertSame(1,$report['missing_candidates']);
        $this->assertSame(1,$report['size_mismatches']);
        $this->assertFalse($report['account_usage_verified']);
        $this->assertStringNotContainsString($prefix,json_encode($report));
        $partial=\App\Http\Controllers\Sensaciones\CloudManagerController::compareDeliveryInventory($rows,$objects,true);
        $this->assertFalse($partial['complete']);$this->assertNull($partial['missing_candidates']);
        $this->expectException(\RuntimeException::class);
        \App\Http\Controllers\Sensaciones\CloudManagerController::compareDeliveryInventory($rows,[['Key'=>'other/private','Size'=>1]],false);
    }
}

