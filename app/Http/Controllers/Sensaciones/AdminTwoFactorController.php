<?php

namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Support\AdminTwoFactor;
use App\Support\Audit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class AdminTwoFactorController extends Controller
{
    private function available(Request $request): Usuario
    {
        abort_unless(config('sensaciones.enabled'),404);
        $user = $request->user();
        abort_unless($user instanceof Usuario && $user->isSuperAdmin() && $user->estado === 'activo',403);
        return $user;
    }

    public function status(Request $request): JsonResponse
    {
        $user = $this->available($request);
        return $this->privateResponse([
            'enabled'=>AdminTwoFactor::isEnabled($user),
            'enrollment_available'=>config('nexora_security.two_factor_enrollment') && Schema::hasTable('nexora_admin_two_factor'),
            'native_clients_notice'=>'Las versiones nativas antiguas deben actualizarse antes de activar esta protección.',
        ]);
    }

    private function reauthenticate(Request $request, bool $needsCode): array
    {
        $user=$this->available($request);
        $data=$request->validate([
            'current_password'=>['required','string','max:255'],
            'codigo_secreto'=>['required','string','max:120'],
            'two_factor_code'=>[$needsCode?'required':'nullable','string','max:32'],
        ]);
        $expected=(string)config('app.admin_secret');
        abort_if($expected === '',503,'No se configuró el código administrativo.');
        if (!Hash::check($data['current_password'],(string)$user->password) || !hash_equals($expected,$data['codigo_secreto'])) {
            Audit::log($request,'nexora_admin_reauth_failed',$user,'Se rechazó una confirmación administrativa.');
            abort(422,'La confirmación de seguridad no es correcta.');
        }
        return [$user,$data];
    }

    public function start(Request $request): JsonResponse
    {
        [$user]=$this->reauthenticate($request,false);
        abort_unless(config('nexora_security.two_factor_enrollment') && Schema::hasTable('nexora_admin_two_factor'),409,'La activación todavía no está habilitada.');
        return $this->privateResponse(['secret'=>AdminTwoFactor::start($user),'expires_in_minutes'=>10]);
    }

    public function confirm(Request $request): JsonResponse
    {
        [$user,$data]=$this->reauthenticate($request,true);
        abort_unless(config('nexora_security.two_factor_enrollment') && Schema::hasTable('nexora_admin_two_factor'),409,'La activación todavía no está habilitada.');
        $codes=AdminTwoFactor::confirm($user,$data['two_factor_code']);
        Audit::log($request,'nexora_two_factor_enabled',$user,'Se activó la autenticación de dos factores.');
        return $this->privateResponse(['enabled'=>true,'recovery_codes'=>$codes]);
    }

    public function regenerate(Request $request): JsonResponse
    {
        [$user,$data]=$this->reauthenticate($request,true);
        abort_unless(AdminTwoFactor::isEnabled($user),409);
        $codes=AdminTwoFactor::regenerate($user,$data['two_factor_code']);
        Audit::log($request,'nexora_two_factor_recovery_rotated',$user,'Se renovaron los códigos de recuperación.');
        return $this->privateResponse(['recovery_codes'=>$codes]);
    }

    public function disable(Request $request): JsonResponse
    {
        [$user,$data]=$this->reauthenticate($request,true);
        abort_unless(AdminTwoFactor::isEnabled($user),409);
        AdminTwoFactor::disable($user,$data['two_factor_code']);
        Audit::log($request,'nexora_two_factor_disabled',$user,'Se desactivó la autenticación de dos factores.');
        return $this->privateResponse(['enabled'=>false]);
    }

    private function privateResponse(array $data): JsonResponse
    {
        return response()->json($data)->header('Cache-Control','private, no-store');
    }
}
