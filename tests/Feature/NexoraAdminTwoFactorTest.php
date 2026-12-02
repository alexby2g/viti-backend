<?php

namespace Tests\Feature;

use App\Models\Usuario;
use App\Support\AdminTotp;
use App\Support\AdminTwoFactor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NexoraAdminTwoFactorTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): Usuario
    {
        return Usuario::create(['nombre'=>'QA','usuario'=>'qa_factor','password'=>'Testing-only-password-42','rol'=>'superadmin','estado'=>'activo']);
    }

    public function test_totp_matches_rfc_6238_sha1_vectors_and_refuses_replay(): void
    {
        $key='GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        foreach ([59=>'287082',1111111109=>'081804',1111111111=>'050471',1234567890=>'005924',2000000000=>'279037',20000000000=>'353130'] as $timestamp=>$code) {
            $this->assertSame($code,AdminTotp::code($key,intdiv($timestamp,30)));
        }
        $this->assertSame(1,AdminTotp::matchingStep($key,'287082',59));
        $this->assertNull(AdminTotp::matchingStep($key,'287082',59,1));
        $this->assertNull(AdminTotp::matchingStep($key,'287082',150));
    }

    public function test_enrollment_is_opt_in_and_recovery_codes_are_one_use(): void
    {
        config(['sensaciones.enabled'=>true,'nexora_security.two_factor_enrollment'=>false,'app.admin_secret'=>'qa-admin-only']);
        $admin=$this->admin();
        Sanctum::actingAs($admin);
        $url='/api/v1/sensaciones/studio/security/two-factor';
        $credentials=['current_password'=>'Testing-only-password-42','codigo_secreto'=>'qa-admin-only'];
        $this->getJson($url)->assertOk()->assertJsonPath('enabled',false)->assertJsonPath('enrollment_available',false);
        $this->postJson($url.'/start',$credentials)->assertStatus(409);
        config(['nexora_security.two_factor_enrollment'=>true]);
        $this->postJson($url.'/start',array_replace($credentials,['codigo_secreto'=>'wrong']))->assertUnprocessable();
        $secret=$this->postJson($url.'/start',$credentials)->assertOk()->json('secret');
        $row=DB::table('nexora_admin_two_factor')->where('user_id',$admin->id)->first();
        $this->assertNotSame($secret,$row->secret_ciphertext);
        $this->assertFalse(AdminTwoFactor::isEnabled($admin));
        $code=AdminTotp::code($secret,intdiv(now()->timestamp,30));
        $codes=$this->postJson($url.'/confirm',$credentials+['two_factor_code'=>$code])->assertOk()->assertJsonPath('enabled',true)->json('recovery_codes');
        $this->assertCount(8,$codes);
        $this->assertTrue(AdminTwoFactor::isEnabled($admin));
        $this->assertFalse(AdminTwoFactor::verify($admin,$code));
        $this->assertTrue(AdminTwoFactor::verify($admin,$codes[0]));
        $this->assertFalse(AdminTwoFactor::verify($admin,$codes[0]));
        $this->assertStringNotContainsString(str_replace('-','',$codes[1]),DB::table('nexora_admin_two_factor')->where('user_id',$admin->id)->value('recovery_hashes'));
        $this->postJson($url.'/disable',$credentials+['two_factor_code'=>$codes[1]])->assertOk();
        $this->assertFalse(AdminTwoFactor::isEnabled($admin));
    }

    public function test_web_login_requires_factor_before_authentication(): void
    {
        config(['app.admin_secret'=>'qa-admin-only','sanctum.stateful'=>['localhost']]);
        $admin=$this->admin();
        $secret=AdminTwoFactor::start($admin);
        $codes=AdminTwoFactor::confirm($admin,AdminTotp::code($secret,intdiv(now()->timestamp,30)));
        $payload=['acceso'=>$admin->usuario,'password'=>'Testing-only-password-42','codigo_secreto'=>'qa-admin-only'];
        $this->withHeader('Origin','http://localhost')->postJson('/api/v1/auth/login',$payload)
            ->assertStatus(428)->assertJsonPath('requires_two_factor',true);
        $this->assertGuest('web');
        $this->postJson('/api/v1/auth/login',$payload+['two_factor_code'=>$codes[0]])->assertOk();
        $this->assertAuthenticatedAs($admin,'web');
    }

    public function test_native_login_requires_factor_for_enrolled_account_and_never_issues_token_without_it(): void
    {
        config(['app.admin_secret'=>'qa-admin-only']);
        $admin=$this->admin();
        $secret=AdminTwoFactor::start($admin);
        $codes=AdminTwoFactor::confirm($admin,AdminTotp::code($secret,intdiv(now()->timestamp,30)));
        $payload=['acceso'=>$admin->usuario,'password'=>'Testing-only-password-42','codigo_secreto'=>'qa-admin-only','device_id'=>'qa-test-device','device_name'=>'QA','platform'=>'android'];
        $this->postJson('/api/v1/mobile/login',$payload)->assertStatus(428)->assertJsonPath('requires_two_factor',true);
        $this->assertSame(0,$admin->tokens()->count());
        $this->postJson('/api/v1/mobile/login',$payload+['two_factor_code'=>$codes[0]])->assertOk()->assertJsonStructure(['token']);
        $this->postJson('/api/v1/mobile/login',$payload+['two_factor_code'=>$codes[0]])->assertUnprocessable();
        $this->assertSame(1,$admin->tokens()->count());
    }
}
