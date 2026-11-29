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
    public function test_quotes_are_private_and_customer_decisions_are_final(): void {
        (require database_path('migrations/2026_11_29_090000_create_nexora_customer_quotes.php'))->up();
        $root='/api/v1/sensaciones/customers';$studio='/api/v1/sensaciones/studio';
        $a=$this->register('70000051');$b=$this->register('70000052');
        $thread=$this->postJson($root.'/threads',['kind'=>'video','subject'=>'Evento','body'=>'Cotizar'],$a)->assertCreated()->json('id');
        $client=$root.'/threads/'.$thread.'/quotes';$admin=$studio.'/customer-inbox/'.$thread.'/quotes';
        $this->getJson($client,$a)->assertNotFound();
        config(['sensaciones.customer_quotes_enabled'=>true]);
        $this->getJson($client)->assertUnauthorized();
        $this->getJson($admin)->assertUnauthorized();
        $this->getJson($client,$a)->assertForbidden();
        $this->getJson($client,$b)->assertNotFound();
        $user=new Usuario(['rol'=>'superadmin']);$user->id=1;Sanctum::actingAs($user);
        $payload=['title'=>'Video de evento','scope'=>'Edición y entrega digital','amount_centavos'=>150000];
        $this->postJson($admin,$payload)->assertStatus(409);
        DB::table('nexora_customers')->whereIn('phone',['+59170000051','+59170000052'])->update(['status'=>'approved']);
        $this->postJson($admin,array_replace($payload,['amount_centavos'=>0]))->assertUnprocessable();
        $quote=$this->postJson($admin,$payload)->assertCreated()->json('id');
        $this->postJson($admin,$payload)->assertStatus(409);
        $this->getJson($client,$a)->assertOk()->assertJsonPath('currency','BOB')->assertJsonPath('quotes.data.0.amount_centavos',150000)->assertJsonMissingPath('quotes.data.0.issued_by');
        $this->patchJson($client.'/'.$quote,['status'=>'accepted'],$b)->assertNotFound();
        $this->patchJson($client.'/'.$quote,['status'=>'accepted'],$a)->assertOk();
        $this->patchJson($client.'/'.$quote,['status'=>'rejected'],$a)->assertStatus(409);
        $this->patchJson($admin.'/'.$quote.'/withdraw',[])->assertStatus(409);
        $this->getJson($admin)->assertOk()->assertJsonPath('quotes.data.0.status','accepted');
    }
    public function test_notification_summaries_scope_latest_sender_and_permissions(): void {
        $root='/api/v1/sensaciones/customers';$admin='/api/v1/sensaciones/studio';
        $a=$this->register('70000031');$b=$this->register('70000032');
        $id=$this->postJson($root.'/threads',['kind'=>'video','subject'=>'Solicitud A','body'=>'Inicio'],$a)->assertCreated()->json('id');
        $other=$this->postJson($root.'/threads',['kind'=>'photo','subject'=>'Solicitud B','body'=>'Inicio'],$b)->assertCreated()->json('id');
        $this->getJson($root.'/notifications')->assertUnauthorized();
        $this->getJson($admin.'/customer-notifications')->assertUnauthorized();
        $this->getJson($root.'/notifications',$a)->assertOk()->assertJsonPath('groups.studio_replies.total',0)->assertJsonPath('groups.reviews_due',null);
        $user=new Usuario(['rol'=>'superadmin']);$user->id=1;Sanctum::actingAs($user);
        $this->getJson($admin.'/customer-notifications')->assertOk()->assertJsonPath('groups.pending_accounts.total',2)->assertJsonPath('groups.awaiting_reply.total',2);
        $this->postJson($admin.'/customer-inbox/'.$id.'/messages',['body'=>'Respuesta'],$a)->assertCreated();
        $this->getJson($admin.'/customer-notifications')->assertOk()->assertJsonPath('groups.awaiting_reply.total',1)->assertJsonPath('groups.awaiting_reply.items.0.thread_id',$other);
        $this->getJson($root.'/notifications',$a)->assertOk()->assertJsonPath('groups.studio_replies.total',1)->assertJsonPath('groups.studio_replies.items.0.thread_id',$id)->assertJsonMissingPath('groups.studio_replies.items.0.body');
        $this->getJson($root.'/notifications',$b)->assertOk()->assertJsonPath('groups.studio_replies.total',0);
        $this->patchJson($admin.'/customer-inbox/'.$id,['status'=>'closed','expected_status'=>'open'])->assertOk();
        $this->getJson($root.'/notifications',$a)->assertOk()->assertJsonPath('groups.studio_replies.total',0);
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

    public function test_attachments_are_private_and_retry_is_idempotent(): void {
        (require database_path('migrations/2026_11_29_060000_create_nexora_customer_attachments.php'))->up();
        config(['sensaciones.customer_attachments_enabled'=>true]);
        \Illuminate\Support\Facades\Storage::fake('private_uploads');
        $root='/api/v1/sensaciones/customers';
        $a=$this->register('70000011');$b=$this->register('70000012');
        $id=$this->postJson($root.'/threads',['kind'=>'photo','subject'=>'Material','body'=>'Archivo privado'],$a)->assertCreated()->json('id');
        $payload=fn()=>['file'=>\Illuminate\Http\UploadedFile::fake()->createWithContent('foto.png',base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=')),
            'request_id'=>'12345678-1234-4234-8234-123456789abc','rights'=>'1'];
        $path=$root.'/threads/'.$id.'/attachments';
        $this->post($path,$payload(),$b+['Accept'=>'application/json'])->assertNotFound();
        $file=$this->post($path,$payload(),$a+['Accept'=>'application/json'])->assertCreated()->json('id');
        $this->post($path,$payload(),$a+['Accept'=>'application/json'])->assertCreated()->assertJsonPath('id',$file);
        $this->assertDatabaseCount('nexora_customer_attachments',1);
        $this->getJson($root.'/threads/'.$id,$a)->assertJsonCount(1,'attachments')->assertJsonMissingPath('attachments.0.path');
        $url=$root.'/attachments/'.$file.'/file';
        $this->get($url,$b+['Accept'=>'application/json'])->assertNotFound();
        $this->get($url,$a)->assertOk()->assertHeader('Content-Type','application/octet-stream');
        $this->getJson('/api/v1/sensaciones/studio/customer-attachments/'.$file.'/file')->assertUnauthorized();
        $user=new Usuario(['rol'=>'superadmin']);$user->id=1;Sanctum::actingAs($user);
        $this->get('/api/v1/sensaciones/studio/customer-attachments/'.$file.'/file')->assertOk();
    }

    public function test_customer_attachment_above_previous_limit_and_new_cap(): void {
        (require database_path('migrations/2026_11_29_060000_create_nexora_customer_attachments.php'))->up();
        config(['sensaciones.customer_attachments_enabled'=>true]);
        \Illuminate\Support\Facades\Storage::fake('private_uploads');
        $root='/api/v1/sensaciones/customers';
        $a=$this->register('70000013');
        $id=$this->postJson($root.'/threads',['kind'=>'video','subject'=>'Material','body'=>'Archivo de prueba'],$a)->assertCreated()->json('id');
        $this->getJson($root.'/availability')->assertOk()->assertJsonPath('attachment_max_bytes',104857600);
        $this->getJson($root.'/threads/'.$id,$a)->assertOk()->assertJsonPath('attachment_max_bytes',104857600);
        $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=');
        $path=$root.'/threads/'.$id.'/attachments';
        $file=\Illuminate\Http\UploadedFile::fake()->createWithContent('foto.png',$png.str_repeat("\0",4*1024*1024));
        $this->post($path,['file'=>$file,'request_id'=>'12345678-1234-4234-8234-123456789abc','rights'=>'1'],$a+['Accept'=>'application/json'])->assertCreated();
        $stored=DB::table('nexora_customer_attachments')->first();
        $this->assertGreaterThan(3145728,(int)$stored->bytes);
        \Illuminate\Support\Facades\Storage::disk('private_uploads')->assertExists($stored->path);
        $oversize=\Illuminate\Http\UploadedFile::fake()->create('large.mp4',102401,'video/mp4');
        $this->post($path,['file'=>$oversize,'request_id'=>'12345678-1234-4234-8234-123456789abd','rights'=>'1'],$a+['Accept'=>'application/json'])->assertUnprocessable();
        $this->assertDatabaseCount('nexora_customer_attachments',1);
    }

    public function test_delivery_draft_publication_review_withdrawal_and_owner_permissions(): void {
        (require database_path('migrations/2026_11_29_070000_create_nexora_customer_deliveries.php'))->up();
        \Illuminate\Support\Facades\Storage::fake('private_uploads');
        $root='/api/v1/sensaciones/customers';$admin='/api/v1/sensaciones/studio';
        $a=$this->register('70000021');$b=$this->register('70000022');
        $thread=$this->postJson($root.'/threads',['kind'=>'photo','subject'=>'Entrega','body'=>'Prueba'],$a)->assertCreated()->json('id');
        $owner=DB::table('nexora_customers')->where('phone','+59170000021')->first();
        $other=DB::table('nexora_customers')->where('phone','+59170000022')->first();
        $this->getJson($root.'/threads/'.$thread,$a)->assertJsonPath('deliveries_enabled',false);
        config(['sensaciones.customer_deliveries_enabled'=>true]);
        $this->getJson($root.'/threads/'.$thread,$a)->assertJsonPath('deliveries_enabled',false);
        $this->postJson($admin.'/customer-inbox/'.$thread.'/deliveries',[])->assertUnauthorized();
        $user=new Usuario(['rol'=>'superadmin']);$user->id=1;Sanctum::actingAs($user);
        foreach([$owner,$other] as $row)$this->patchJson($admin.'/customers/'.$row->id,['status'=>'approved','expected_status'=>'pending'])->assertOk();
        $payload=fn()=>['title'=>'Vista final','file'=>\Illuminate\Http\UploadedFile::fake()->createWithContent('foto.png',base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=')),
            'request_id'=>'12345678-1234-4234-8234-123456789abc','rights'=>'1'];
        $path=$admin.'/customer-inbox/'.$thread.'/deliveries';
        $id=$this->post($path,$payload(),['Accept'=>'application/json'])->assertCreated()->assertJsonPath('status','draft')->assertJsonMissingPath('path')->json('id');
        $this->post($path,$payload(),['Accept'=>'application/json'])->assertCreated()->assertJsonPath('id',$id);
        $this->assertDatabaseCount('nexora_customer_deliveries',1);
        $this->assertDatabaseHas('nexora_delivery_quota_lock',['id'=>1]);
        // Simulate prior registered usage across other customers without writing large objects.
        $fixture=(array)DB::table('nexora_customer_deliveries')->find($id);unset($fixture['id']);$fixture['request_id']='12345678-1234-4234-8234-123456789abd';$fixture['customer_id']=$other->id;$fixture['bytes']=262144000;$fixture['status']='withdrawn';
        $fixtureId=DB::table('nexora_customer_deliveries')->insertGetId($fixture);
        $next=$payload();$next['request_id']='12345678-1234-4234-8234-123456789abe';
        $this->post($path,$next,['Accept'=>'application/json'])->assertStatus(409);
        $this->post($path,$payload(),['Accept'=>'application/json'])->assertCreated()->assertJsonPath('id',$id);
        DB::table('nexora_customer_deliveries')->where('id',$fixtureId)->delete();
        $this->getJson($root.'/threads/'.$thread,$a)->assertJsonCount(0,'deliveries');
        $url=$root.'/deliveries/'.$id;
        $this->getJson($url.'/file',$a)->assertNotFound();
        $this->patchJson($admin.'/customer-deliveries/'.$id,['status'=>'ready','expected_status'=>'draft'])->assertOk();
        $this->getJson($root.'/threads/'.$thread,$a)->assertJsonCount(1,'deliveries')->assertJsonMissingPath('deliveries.0.path');
        $this->getJson($root.'/notifications',$a)->assertOk()->assertJsonPath('groups.reviews_due.total',1)->assertJsonPath('groups.reviews_due.items.0.delivery_id',$id);
        $this->getJson($root.'/notifications',$b)->assertOk()->assertJsonPath('groups.reviews_due.total',0);
        $this->getJson($url.'/file',$b)->assertNotFound();
        $this->patchJson($url.'/review',['status'=>'approved'],$b)->assertNotFound();
        $this->get($url.'/file',$a)->assertOk()->assertHeader('Content-Type','application/octet-stream');
        $this->patchJson($url.'/review',['status'=>'revision'],$a)->assertUnprocessable();
        $this->patchJson($url.'/review',['status'=>'revision','feedback'=>'Ajustar color'],$a)->assertOk();
        $this->getJson($admin.'/customer-notifications')->assertOk()->assertJsonPath('groups.revisions.total',1)->assertJsonPath('groups.revisions.items.0.delivery_id',$id);
        $this->getJson($root.'/notifications',$a)->assertOk()->assertJsonPath('groups.reviews_due.total',0);
        $this->patchJson($url.'/review',['status'=>'approved'],$a)->assertStatus(409);
        $this->patchJson($admin.'/customer-deliveries/'.$id,['status'=>'withdrawn','expected_status'=>'revision'])->assertOk();
        $this->getJson($url.'/file',$a)->assertNotFound();
        $this->getJson($root.'/threads/'.$thread,$a)->assertJsonCount(0,'deliveries');
        $this->getJson($admin.'/customer-inbox/'.$thread)->assertJsonPath('deliveries.0.status','withdrawn');
    }

    public function test_flag_and_invalid_login(): void {
        $root='/api/v1/sensaciones/customers';
        $this->postJson($root.'/login',['phone'=>'70000003','password'=>'incorrecta'])->assertUnauthorized();
        config(['sensaciones.customer_inbox_enabled'=>false]);
        $this->getJson($root.'/availability')->assertNotFound();
    }
}
