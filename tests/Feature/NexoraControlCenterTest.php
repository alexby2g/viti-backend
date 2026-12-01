<?php
namespace Tests\Feature;
use App\Http\Controllers\Sensaciones\ControlCenterController;
use Illuminate\Http\Request;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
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
    public function test_storage_configuration_shows_only_safe_presence_indicators_and_upload_limits(): void {
        foreach(['sensaciones_media','sensaciones_collections','sensaciones_settings','sensaciones_uploads','sensaciones_import_items'] as $table) {
            if(!Schema::hasTable($table)) Schema::create($table,fn(Blueprint $t)=>$t->id());
        }
        config([
            'filesystems.disks.private_uploads.driver'=>'s3',
            'filesystems.disks.private_uploads.bucket'=>'viti-private',
            'filesystems.disks.private_uploads.key'=>'private-test-access-key',
            'filesystems.disks.private_uploads.secret'=>'private-test-secret-key',
            'filesystems.disks.private_uploads.endpoint'=>'https://account-test.r2.cloudflarestorage.com',
            'filesystems.disks.private_uploads.region'=>'auto',
            'sensaciones.enabled'=>true,
            'sensaciones.direct_uploads'=>true,
        ]);

        $data=app(ControlCenterController::class)->show(Request::create('/'))->getData(true);
        $storage=$data['storage'];

        $this->assertTrue($storage['configured']);
        $this->assertFalse($storage['connection_verified']);
        $this->assertTrue($storage['direct_uploads_enabled']);
        $this->assertTrue($storage['module_enabled']);
        $this->assertTrue($storage['schema_ready']);
        $this->assertTrue($storage['direct_uploads_configured']);
        $this->assertSame(262144000,$storage['max_video_bytes']);
        $this->assertSame(15728640,$storage['max_photo_bytes']);
        $this->assertTrue($storage['configuration']['driver_is_s3']);
        $this->assertTrue($storage['configuration']['access_key_present']);
        $this->assertTrue($storage['configuration']['secret_key_present']);
        $this->assertSame('account-test.r2.cloudflarestorage.com',$storage['configuration']['endpoint_host']);
        $this->assertSame('viti-private',$storage['configuration']['bucket']);

        $serialized=json_encode($storage);
        $this->assertStringNotContainsString('private-test-access-key',$serialized);
        $this->assertStringNotContainsString('private-test-secret-key',$serialized);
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

