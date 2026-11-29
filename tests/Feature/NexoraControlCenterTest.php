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
        $this->assertFalse($data['storage']['connection_verified']);
        $this->assertFalse($data['storage']['physical_usage_verified']);
        $this->assertArrayNotHasKey('secret',$data['storage']);
        $this->getJson('/api/v1/sensaciones/studio/control-center')->assertUnauthorized();
    }
}
