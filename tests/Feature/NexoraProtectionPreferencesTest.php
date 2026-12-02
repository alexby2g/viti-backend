<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Support\SecuritySignals;
use App\Services\Sensaciones\SecurityDigestService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NexoraProtectionPreferencesTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $name,string $role='superadmin'): Usuario
    {
        return Usuario::create(['nombre'=>'QA','usuario'=>$name,'correo'=>$name.'@example.test','password'=>'QA-only-password-42','rol'=>$role,'estado'=>'activo']);
    }

    public function test_preferences_require_current_credentials_and_only_allow_own_observations(): void
    {
        config(['sensaciones.enabled'=>true,'app.admin_secret'=>'qa-code','services.brevo.api_key'=>'qa-test-key','services.brevo.from_email'=>'sender@example.test']);
        $admin=$this->user('protection_admin');
        $other=$this->user('other_admin');
        $normal=$this->user('normal_user','administrador');
        $request=\Illuminate\Http\Request::create('/login','POST');
        $request->setUserResolver(fn()=>$admin);
        SecuritySignals::login($request,$admin,'web','qa-own-browser');
        SecuritySignals::login($request,$other,'native','qa-other-device');
        $own=DB::table('auditoria')->where('entidad_id',$admin->id)->where('accion','nexora_device_first_seen')->value('id');
        $foreign=DB::table('auditoria')->where('entidad_id',$other->id)->where('accion','nexora_device_first_seen')->value('id');
        $url='/api/v1/sensaciones/studio/protection';
        Sanctum::actingAs($normal);
        $this->getJson($url)->assertForbidden();
        Sanctum::actingAs($admin);
        $this->getJson($url)->assertOk()->assertJsonCount(1,'devices')->assertJsonPath('devices.0.trusted',false);
        $payload=['current_password'=>'QA-only-password-42','codigo_secreto'=>'qa-code','trusted_events'=>[$own],'email_devices'=>true,'email_permissions'=>false,'email_failures'=>false];
        $this->putJson($url,array_replace($payload,['codigo_secreto'=>'wrong']))->assertUnprocessable();
        $this->putJson($url,array_replace($payload,['trusted_events'=>[$foreign]]))->assertUnprocessable();
        $this->putJson($url,$payload)->assertOk()->assertJsonPath('devices.0.trusted',true)->assertJsonPath('email.devices',true);
        $this->getJson($url)->assertOk()->assertJsonPath('devices.0.trusted',true);
        $this->assertDatabaseHas('nexora_admin_preferences',['user_id'=>$admin->id,'email_devices'=>true]);
    }

    public function test_digest_is_opt_in_aggregated_and_sent_once_per_day(): void
    {
        config(['sensaciones.enabled'=>true,'services.brevo.api_key'=>'qa-fake-key','services.brevo.from_email'=>'sender@example.test','services.brevo.api_url'=>'https://api.brevo.com/v3']);
        Http::fake(['https://api.brevo.com/v3/smtp/email'=>Http::response(['messageId'=>'qa'],201)]);
        $admin=$this->user('digest_admin');
        $other=$this->user('digest_no_opt_in');
        DB::table('nexora_admin_preferences')->insert(['user_id'=>$admin->id,'email_devices'=>true,'email_permissions'=>false,'email_failures'=>false,'created_at'=>now(),'updated_at'=>now()]);
        foreach([$admin,$other] as $user){
            DB::table('auditoria')->insert(['usuario_id'=>$user->id,'entidad_tipo'=>Usuario::class,'entidad_id'=>$user->id,'accion'=>'nexora_device_new','datos'=>json_encode(['device_fingerprint'=>'private-fingerprint']),'ip'=>'203.0.113.10','created_at'=>now()->subDay(),'updated_at'=>now()->subDay()]);
        }
        $this->assertSame(1,app(SecurityDigestService::class)->run());
        $this->assertSame(0,app(SecurityDigestService::class)->run());
        Http::assertSentCount(1);
        Http::assertSent(fn($r)=>$r['to'][0]['email']===$admin->correo && str_contains($r['textContent'],'Nuevos dispositivos: 1') && !str_contains($r['textContent'],'private-fingerprint') && !str_contains($r['textContent'],'203.0.113.10'));
    }

    public function test_backup_summary_is_private_and_never_exposes_storage_paths(): void
    {
        config(['sensaciones.enabled'=>true]);
        $admin=$this->user('backup_admin');
        DB::table('system_backups')->insert(['status'=>'verified','source'=>'manual','disk'=>'private_uploads','path'=>'system-backups/private.dump','size_bytes'=>1024,'checksum_sha256'=>str_repeat('a',64),'started_at'=>now(),'verified_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        Sanctum::actingAs($admin);
        $response=$this->getJson('/api/v1/sensaciones/studio/backups')->assertOk()->assertJsonPath('fresh',true)->assertJsonPath('verified_count',1)->assertJsonPath('restore_from_ui',false);
        $this->assertStringNotContainsString('private.dump',$response->getContent());
    }
}
