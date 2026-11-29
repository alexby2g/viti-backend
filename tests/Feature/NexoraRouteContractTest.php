<?php
namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NexoraRouteContractTest extends TestCase
{
    public function test_admin_routes_retain_auth_and_superadmin_middleware(): void {
        $paths=['studio/overview','studio/media','studio/control-center','studio/community',
            'studio/community/creators','studio/community/creators/{id}/access',
            'studio/community/creator-uploads/{id}','studio/community/assets/{id}'];
        $routes=Route::getRoutes()->getRoutes();
        foreach($paths as $path){
            $matches=array_filter($routes,fn($route)=>$route->uri()==='api/v1/sensaciones/'.$path);
            $this->assertNotEmpty($matches,$path);
            foreach($matches as $route){
                $middleware=$route->gatherMiddleware();
                $this->assertContains('auth:sanctum',$middleware,$path);
                $this->assertContains('superadmin',$middleware,$path);
            }
        }
    }

    public function test_creator_flags_are_disabled_by_default_in_ci(): void {
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite',config('database.default'));
        $this->assertSame(':memory:',config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
        foreach(['community_enabled','community_assets_enabled','creator_profiles_enabled',
            'creator_access_enabled','creator_uploads_enabled','creator_cloud_enabled'] as $flag){
            config(['sensaciones.'.$flag=>false]);
        }
        $this->getJson('/api/v1/sensaciones/community')->assertNotFound();
        $this->getJson('/api/v1/sensaciones/community/creators')->assertNotFound();
        $this->getJson('/api/v1/sensaciones/creator-access/availability')->assertNotFound();
        $this->getJson('/api/v1/sensaciones/studio/control-center')->assertUnauthorized();
        $user=new Usuario(['rol'=>'administrador']);$user->id=1;
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/sensaciones/studio/control-center')->assertForbidden();
    }
}
