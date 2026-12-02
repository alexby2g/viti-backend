<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NexoraSecurityCenterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sensaciones.enabled' => true]);
    }

    public function test_security_center_is_restricted_to_superadmins(): void
    {
        $admin = $this->user('admin_seguridad', 'administrador');
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/sensaciones/studio/security')->assertForbidden();
        $this->getJson('/api/v1/sensaciones/studio/security/sessions')->assertForbidden();
        $this->getJson('/api/v1/sensaciones/studio/security/export')->assertForbidden();
    }

    public function test_overview_counts_failed_logins_and_flags_repeated_ip_attempts(): void
    {
        $admin = $this->user('super_seguridad', 'superadmin');
        Sanctum::actingAs($admin);

        for ($i = 0; $i < 5; $i++) {
            DB::table('auditoria')->insert([
                'usuario_id' => null,
                'accion' => 'inicio_sesion_fallido',
                'descripcion' => 'Se rechazó un intento de inicio de sesión.',
                'datos' => json_encode(['motivo' => 'credenciales_invalidas', 'identificador_hash' => hash('sha256', 'cuenta')]),
                'ip' => '203.0.113.25',
                'created_at' => now()->subMinutes($i),
                'updated_at' => now()->subMinutes($i),
            ]);
        }
        DB::table('auditoria')->insert([
            'usuario_id' => $admin->id,
            'accion' => 'inicio_sesion',
            'descripcion' => 'Inicio de sesión correcto.',
            'ip' => '203.0.113.25',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('auditoria')->insert([
            'usuario_id' => $admin->id,
            'accion' => 'usuario_permisos_actualizados',
            'descripcion' => 'Se modificó el rol o el estado de una cuenta.',
            'ip' => '203.0.113.25',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->getJson('/api/v1/sensaciones/studio/security')->assertOk();
        $response->assertJsonPath('summary.failed_logins_24h', 5)
            ->assertJsonPath('summary.successful_logins_24h', 1)
            ->assertJsonPath('summary.suspicious_ips_15m', 1)
            ->assertJsonPath('alerts.0.ip', '203.0.113.25')
            ->assertJsonPath('alerts.0.attempts', 5)
            ->assertJsonPath('admin_alerts.0.action', 'usuario_permisos_actualizados')
            ->assertJsonPath('recent_failures.0.reason', 'Credenciales incorrectas');
        $this->assertStringNotContainsString(hash('sha256', 'cuenta'), $response->getContent());
    }

    public function test_superadmin_can_review_and_revoke_a_native_session_with_current_password(): void
    {
        $admin = $this->user('super_sesiones', 'superadmin');
        $target = $this->user('usuario_sesiones', 'administrador');
        $token = $target->createToken('viti-native:device-android-01', [
            'viti-native', 'platform:android',
        ], now()->addDays(30))->accessToken;

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/sensaciones/studio/security/sessions')
            ->assertOk()
            ->assertJsonFragment([
                'user_id' => $target->id,
                'username' => $target->usuario,
                'platform' => 'android',
            ])
            ->assertJsonFragment(['device_label' => 'Dispositivo · '.strtoupper(substr(hash('sha256', 'viti-native:device-android-01'), 0, 6))]);

        $this->deleteJson('/api/v1/sensaciones/studio/security/sessions/'.$token->id, [
            'current_password' => 'incorrecta',
        ])->assertUnprocessable();

        $this->assertDatabaseHas('personal_access_tokens', ['id' => $token->id]);
        $this->deleteJson('/api/v1/sensaciones/studio/security/sessions/'.$token->id, [
            'current_password' => 'Strong-Security-Password-42',
        ])->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $token->id]);
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'sesion_admin_revocada',
            'usuario_id' => $admin->id,
            'entidad_id' => $target->id,
        ]);
    }

    public function test_admin_can_revoke_all_native_sessions_of_a_user(): void
    {
        $admin = $this->user('super_revoke', 'superadmin');
        $target = $this->user('usuario_revoke', 'administrador');
        $first = $target->createToken('viti-native:device-one', ['viti-native', 'platform:android'], now()->addDays(30))->accessToken;
        $second = $target->createToken('viti-native:device-two', ['viti-native', 'platform:windows'], now()->addDays(30))->accessToken;

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/sensaciones/studio/security/users/'.$target->id.'/sessions/revoke', [
            'current_password' => 'Strong-Security-Password-42',
        ])->assertOk()->assertJsonPath('revoked', 2);

        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $first->id]);
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $second->id]);
        $this->assertDatabaseHas('auditoria', [
            'accion' => 'sesiones_usuario_revocadas',
            'usuario_id' => $admin->id,
            'entidad_id' => $target->id,
        ]);
    }

    public function test_security_events_can_be_exported_as_excel_compatible_csv(): void
    {
        $admin = $this->user('super_export', 'superadmin');
        Sanctum::actingAs($admin);
        DB::table('auditoria')->insert([
            'usuario_id' => $admin->id,
            'accion' => 'inicio_sesion_fallido',
            'descripcion' => 'Intento de acceso rechazado.',
            'datos' => json_encode(['motivo' => 'credenciales_invalidas']),
            'ip' => '203.0.113.50',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $response = $this->get('/api/v1/sensaciones/studio/security/export');
        $response->assertOk();
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('content-type'));
        $this->assertStringContainsString('Acceso web rechazado', $response->streamedContent());
        $this->assertStringContainsString('203.0.113.50', $response->streamedContent());
    }

    public function test_user_role_and_status_changes_are_audited_without_recording_password_values(): void
    {
        $admin = $this->user('super_roles', 'superadmin');
        $target = $this->user('cuenta_cambios', 'administrador');
        Sanctum::actingAs($admin);

        $this->putJson('/api/v1/usuarios/'.$target->id, [
            'nombre' => $target->nombre,
            'apellido' => $target->apellido,
            'usuario' => $target->usuario,
            'documento' => $target->documento,
            'telefono' => $target->telefono,
            'correo' => $target->correo,
            'rol' => 'soporte',
            'estado' => 'inactivo',
        ])->assertOk();

        $audit = DB::table('auditoria')
            ->where('accion', 'usuario_permisos_actualizados')
            ->where('usuario_id', $admin->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $details = json_decode((string) $audit->datos, true) ?: [];
        $this->assertContains('rol', $details['changed_fields']);
        $this->assertContains('estado', $details['changed_fields']);
        $this->assertSame('administrador', $details['previous_role']);
        $this->assertSame('soporte', $details['current_role']);
        $this->assertFalse($details['password_changed']);
    }

    public function test_security_notifications_are_private_and_do_not_return_device_fingerprints(): void
    {
        $admin = $this->user('notification_admin', 'superadmin');
        $other = $this->user('notification_regular', 'administrador');
        $request = \Illuminate\Http\Request::create('/login', 'POST', [], [], [], ['REMOTE_ADDR'=>'203.0.113.77']);
        $request->setUserResolver(fn () => $admin);
        \App\Support\SecuritySignals::login($request, $admin, 'web', 'browser-one');
        \App\Support\SecuritySignals::login($request, $admin, 'web', 'browser-one');
        \App\Support\SecuritySignals::login($request, $admin, 'web', 'browser-two');
        $this->assertSame(1, DB::table('auditoria')->where('accion','nexora_device_first_seen')->count());
        $this->assertSame(1, DB::table('auditoria')->where('accion','nexora_device_new')->count());

        Sanctum::actingAs($other);
        $this->getJson('/api/v1/sensaciones/studio/security/notifications')->assertForbidden();
        $this->getJson('/api/v1/sensaciones/studio/security/web-sessions')->assertForbidden();
        Sanctum::actingAs($admin);
        $response = $this->getJson('/api/v1/sensaciones/studio/security/notifications')->assertOk()
            ->assertJsonFragment(['action'=>'nexora_device_new','target'=>$admin->usuario]);
        $this->assertStringNotContainsString('device_fingerprint', $response->getContent());
        $this->assertStringNotContainsString('browser-two', $response->getContent());
    }

    public function test_repeated_failures_create_a_persistent_warning_without_duplicate_on_next_attempt(): void
    {
        $admin = $this->user('notification_failures', 'superadmin');
        $request = \Illuminate\Http\Request::create('/login','POST',[],[],[],['REMOTE_ADDR'=>'203.0.113.78']);
        for ($i=0; $i<6; $i++) {
            DB::table('auditoria')->insert(['accion'=>'inicio_sesion_fallido','ip'=>'203.0.113.78','created_at'=>now(),'updated_at'=>now()]);
            \App\Support\SecuritySignals::failedLogin($request);
        }
        $this->assertSame(1, DB::table('auditoria')->where('accion','nexora_repeated_login_failures')->count());
        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/sensaciones/studio/security/notifications')->assertOk()
            ->assertJsonFragment(['action'=>'nexora_repeated_login_failures','severity'=>'warning']);
    }

    public function test_web_session_revocation_requires_database_driver_and_both_credentials(): void
    {
        $admin = $this->user('web_security_admin', 'superadmin');
        $target = $this->user('web_security_target', 'administrador');
        Sanctum::actingAs($admin);
        config(['session.driver'=>'array']);
        $this->getJson('/api/v1/sensaciones/studio/security/web-sessions')->assertOk()->assertJsonPath('available',false);
        $this->postJson('/api/v1/sensaciones/studio/security/web-sessions/'.$target->id.'/revoke',[])->assertStatus(409);

        config(['session.driver'=>'database','session.connection'=>null,'session.table'=>'sessions','app.admin_secret'=>'test-only-admin-code']);
        DB::table('sessions')->insert([
            ['id'=>'test-target-web-session','user_id'=>$target->id,'payload'=>'test','last_activity'=>now()->timestamp],
            ['id'=>'test-unrelated-web-session','user_id'=>$admin->id,'payload'=>'test','last_activity'=>now()->timestamp],
        ]);
        $response = $this->getJson('/api/v1/sensaciones/studio/security/web-sessions')->assertOk()->assertJsonPath('available',true);
        $response->assertJsonFragment(['user_id'=>$target->id,'total'=>1]);
        $this->assertStringNotContainsString('test-target-web-session',$response->getContent());
        $url='/api/v1/sensaciones/studio/security/web-sessions/'.$target->id.'/revoke';
        $this->postJson($url,['current_password'=>'Strong-Security-Password-42','codigo_secreto'=>'wrong'])->assertUnprocessable();
        $this->assertDatabaseHas('sessions',['id'=>'test-target-web-session']);
        $this->postJson($url,['current_password'=>'Strong-Security-Password-42','codigo_secreto'=>'test-only-admin-code'])->assertOk()->assertJsonPath('revoked',1);
        $this->assertDatabaseMissing('sessions',['id'=>'test-target-web-session']);
        $this->assertDatabaseHas('sessions',['id'=>'test-unrelated-web-session']);
    }

    private function user(string $username, string $role): Usuario
    {
        return Usuario::create([
            'nombre' => 'Cuenta '.str_replace('_', ' ', $username),
            'apellido' => 'Prueba',
            'usuario' => $username,
            'documento' => (string) (9000000 + random_int(1000, 9999)),
            'telefono' => (string) (7000000 + random_int(1000, 9999)),
            'correo' => $username.'@example.test',
            'password' => 'Strong-Security-Password-42',
            'rol' => $role,
            'estado' => 'activo',
        ]);
    }
}
