<?php
namespace Tests\Feature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use App\Models\Usuario;
use Tests\TestCase;

class NexoraCustomerInboxTest extends TestCase {
    protected function setUp(): void {
        parent::setUp();
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite',config('database.default'));
        $this->assertSame(':memory:',config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
        (require database_path('migrations/2026_11_29_050000_create_nexora_customer_inbox.php'))->up();
        config(['sensaciones.enabled'=>true,'sensaciones.customer_inbox_enabled'=>true]);
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
    }
    private function register(string $phone): array {
        $p=['full_name'=>'Cliente de prueba','phone'=>$phone,'password'=>'PruebaNexora123'];
        $root='/api/v1/sensaciones/customers';
        $this->postJson($root.'/register',$p)->assertCreated()->assertJsonPath('status','pending');
        $token=$this->postJson($root.'/login',$p)->assertOk()->json('token');
        return ['X-Nexora-Customer-Token'=>$token];
    }
    public function test_private_requests_and_approval(): void {
        $root='/api/v1/sensaciones/customers';$admin='/api/v1/sensaciones/studio';
        $a=$this->register('70000001');$b=$this->register('70000002');
        $row=DB::table('nexora_customers')->where('phone','+59170000001')->first();
        $this->assertTrue(Hash::check('PruebaNexora123',$row->password_hash));
        $this->assertNotSame($a['X-Nexora-Customer-Token'],$row->session_hash);
        $payload=['kind'=>'video','subject'=>'Video de evento','body'=>'Quiero una cotización.'];
        $id=$this->postJson($root.'/threads',$payload,$a)->assertCreated()->json('id');
        $this->postJson($root.'/threads',$payload,$a)->assertForbidden();
        $this->getJson($root.'/threads/'.$id,$b)->assertNotFound();
        $this->postJson($root.'/threads/'.$id.'/messages',['body'=>'Hola'],$b)->assertNotFound();
        $this->postJson($root.'/threads/'.$id.'/messages',['body'=>'Hola'],$a)->assertForbidden();
        $this->getJson($admin.'/customers')->assertUnauthorized();
        $user=new Usuario(['rol'=>'superadmin']);$user->id=1;Sanctum::actingAs($user);
        $this->getJson($admin.'/customers')->assertOk()->assertJsonMissingPath('data.0.password_hash')->assertJsonMissingPath('data.0.session_hash');
        $this->patchJson($admin.'/customers/'.$row->id,['status'=>'approved','expected_status'=>'pending'])->assertOk();
        $this->postJson($admin.'/customer-inbox/'.$id.'/messages',['body'=>'Gracias por escribir.'])->assertCreated();
        $this->postJson($root.'/threads/'.$id.'/messages',['body'=>'Gracias'],$a)->assertCreated();
        $this->getJson($root.'/threads/'.$id,$a)->assertOk()->assertJsonCount(3,'messages.data')->assertJsonMissingPath('messages.data.0.admin_id');
        $this->patchJson($admin.'/customers/'.$row->id,['status'=>'suspended','expected_status'=>'approved'])->assertOk();
        $this->getJson($root.'/dashboard',$a)->assertUnauthorized();
    }
    public function test_normalized_phone_unique_and_session_replaced(): void {
        $root='/api/v1/sensaciones/customers';
        $a=$this->register('70000009');
        $p=['full_name'=>'Otra persona','phone'=>'+591 70000009','password'=>'PruebaNexora123'];
        $this->postJson($root.'/register',$p)->assertStatus(409);
        $this->assertDatabaseCount('nexora_customers',1);
        $this->postJson($root.'/login',['phone'=>'70000009','password'=>'incorrecta'])->assertUnauthorized();
        $next=$this->postJson($root.'/login',$p)->assertOk()->json('token');
        $this->getJson($root.'/dashboard',$a)->assertUnauthorized();
        $headers=['X-Nexora-Customer-Token'=>$next];
        $this->getJson($root.'/dashboard',$headers)->assertOk();
        $this->postJson($root.'/logout',[],$headers)->assertOk();
        $this->getJson($root.'/dashboard',$headers)->assertUnauthorized();
        $user=new Usuario(['rol'=>'administrador']);$user->id=2;Sanctum::actingAs($user);
        $this->getJson('/api/v1/sensaciones/studio/customers')->assertForbidden();
    }

    public function test_flag_and_invalid_login(): void {
        $root='/api/v1/sensaciones/customers';
        $this->postJson($root.'/login',['phone'=>'70000003','password'=>'incorrecta'])->assertUnauthorized();
        config(['sensaciones.customer_inbox_enabled'=>false]);
        $this->getJson($root.'/availability')->assertNotFound();
    }
}
