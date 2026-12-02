<?php

namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use App\Support\Audit;
use App\Support\AdminTwoFactor;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

class StudioProtectionController extends Controller
{
    private const TABLE = 'nexora_admin_preferences';

    private function admin(Request $request): Usuario
    {
        abort_unless(config('sensaciones.enabled'),404);
        $user=$request->user();
        abort_unless($user instanceof Usuario && $user->isSuperAdmin() && $user->estado==='activo',403);
        abort_unless(Schema::hasTable(self::TABLE),503,'Preferencias no disponibles.');
        return $user;
    }

    private function devices(Usuario $user)
    {
        return DB::table('auditoria')->where('entidad_tipo',Usuario::class)
            ->where('entidad_id',$user->id)->whereIn('accion',['nexora_device_first_seen','nexora_device_new']);
    }

    public function index(Request $request): JsonResponse
    {
        $user=$this->admin($request);
        $preferences=DB::table(self::TABLE)->where('user_id',$user->id)->first();
        $trusted=json_decode((string)($preferences->trusted_events??'[]'),true)?:[];
        $devices=$this->devices($user)->orderByDesc('id')->limit(50)->get(['id','datos','created_at']);
        // Keep explicitly recognized entries visible even when older than the latest 50 observations.
        if ($trusted) $devices=$devices->concat($this->devices($user)->whereIn('id',$trusted)->get(['id','datos','created_at']))->unique('id')->sortByDesc('id')->values();
        return response()->json([
            'devices'=>$devices->map(function($row)use($trusted){
                $data=json_decode((string)$row->datos,true)?:[];
                return ['id'=>(int)$row->id,'channel'=>($data['channel']??'')==='native'?'native':'web',
                    'first_seen'=>$row->created_at,'trusted'=>in_array((int)$row->id,$trusted,true)];
            })->values(),
            'email'=>['devices'=>(bool)($preferences->email_devices??false),'permissions'=>(bool)($preferences->email_permissions??false),'failures'=>(bool)($preferences->email_failures??false)],
            'email_available'=>filter_var($user->correo,FILTER_VALIDATE_EMAIL)!==false && filled(config('services.brevo.api_key')) && filled(config('services.brevo.from_email')),
            'last_digest_date'=>$preferences->last_digest_date??null,
            'two_factor_required'=>AdminTwoFactor::isEnabled($user),
        ])->header('Cache-Control','private, no-store');
    }

    public function save(Request $request): JsonResponse
    {
        $user=$this->admin($request);
        $data=$request->validate([
            'current_password'=>['required','string','max:255'],
            'codigo_secreto'=>['required','string','max:120'],
            'two_factor_code'=>['nullable','string','max:32'],
            'trusted_events'=>['present','array','max:20'],
            'trusted_events.*'=>['integer','distinct','min:1'],
            'email_devices'=>['required','boolean'],
            'email_permissions'=>['required','boolean'],
            'email_failures'=>['required','boolean'],
        ]);
        $expected=(string)config('app.admin_secret');
        abort_if($expected==='',503,'Código administrativo no configurado.');
        abort_unless(Hash::check($data['current_password'],$user->password)&&hash_equals($expected,$data['codigo_secreto']),422,'Confirmación incorrecta.');
        $ids=array_map('intval',$data['trusted_events']);
        abort_unless($this->devices($user)->whereIn('id',$ids)->count()===count($ids),422,'Algún dispositivo no pertenece a tu cuenta.');
        $emailEnabled=$data['email_devices']||$data['email_permissions']||$data['email_failures'];
        abort_if($emailEnabled && (!filter_var($user->correo,FILTER_VALIDATE_EMAIL)||!filled(config('services.brevo.api_key'))||!filled(config('services.brevo.from_email'))),422,'El correo de tu cuenta o el proveedor no está configurado.');
        if(AdminTwoFactor::isEnabled($user)){
            abort_unless(AdminTwoFactor::verify($user,(string)($data['two_factor_code']??'')),422,'Código 2FA incorrecto o reutilizado.');
        }
        DB::transaction(function()use($user,$data,$ids){
            Usuario::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            DB::table(self::TABLE)->updateOrInsert(['user_id'=>$user->id],[
                'trusted_events'=>json_encode($ids,JSON_THROW_ON_ERROR),
                'email_devices'=>$data['email_devices'],'email_permissions'=>$data['email_permissions'],'email_failures'=>$data['email_failures'],
                'updated_at'=>now(),'created_at'=>now(),
            ]);
        });
        Audit::log($request,'nexora_protection_preferences_updated',$user,'Se modificaron las preferencias de seguridad de la cuenta.',['trusted_count'=>count($ids),'email_enabled'=>(bool)$emailEnabled]);
        return $this->index($request);
    }

    public function backups(Request $request): JsonResponse
    {
        $this->admin($request);
        abort_unless(Schema::hasTable('system_backups'),503,'Registro de respaldos no disponible.');
        $query=DB::table('system_backups');
        $last=(clone $query)->where('status','verified')->whereNotNull('verified_at')->max('verified_at');
        return response()->json([
            'verified_count'=>(clone $query)->where('status','verified')->count(),
            'last_verified_at'=>$last,
            'fresh'=>$last!==null && \Illuminate\Support\Carbon::parse($last)->gte(now()->subHours(48)),
            'data'=>$query->orderByDesc('id')->limit(12)->get(['id','status','source','size_bytes','checksum_sha256','started_at','verified_at']),
            'scope'=>'database_only','restore_from_ui'=>false,
        ])->header('Cache-Control','private, no-store');
    }
}
