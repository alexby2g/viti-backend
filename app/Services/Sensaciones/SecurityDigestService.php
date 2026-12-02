<?php

namespace App\Services\Sensaciones;

use App\Models\Usuario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

final class SecurityDigestService
{
    public function run(): int
    {
        if (!config('sensaciones.enabled') || !Schema::hasTable('nexora_admin_preferences')) return 0;
        $key=trim((string)config('services.brevo.api_key'));
        $from=trim((string)config('services.brevo.from_email'));
        if ($key==='' || !filter_var($from,FILTER_VALIDATE_EMAIL)) return 0;

        $day=now()->subDay()->toDateString();
        $start=now()->subDay()->startOfDay();
        $end=$start->copy()->addDay();
        $sent=0;
        $preferences=DB::table('nexora_admin_preferences')->where(function($query){
            $query->where('email_devices',true)->orWhere('email_permissions',true)->orWhere('email_failures',true);
        })->where(function($query)use($day){$query->whereNull('last_digest_date')->orWhere('last_digest_date','<',$day);})
            ->orderBy('user_id')->limit(100)->get();

        foreach($preferences as $pref){
            $user=Usuario::query()->find($pref->user_id);
            if (!$user || !$user->isSuperAdmin() || $user->estado!=='activo' || !filter_var($user->correo,FILTER_VALIDATE_EMAIL)) continue;
            $events=DB::table('auditoria')->where('created_at','>=',$start)->where('created_at','<',$end);
            $own=(clone $events)->where('entidad_tipo',Usuario::class)->where('entidad_id',$user->id);
            $counts=[
                'Nuevos dispositivos'=>$pref->email_devices?(clone $own)->where('accion','nexora_device_new')->count():0,
                'Cambios de seguridad y permisos'=>$pref->email_permissions?(clone $own)->whereIn('accion',['usuario_permisos_actualizados','usuario_negocio_actualizado','usuario_negocio_desactivado','nexora_admin_password_changed','nexora_two_factor_enabled','nexora_two_factor_disabled'])->count():0,
                'Alertas de intentos repetidos'=>$pref->email_failures?(clone $events)->where('accion','nexora_repeated_login_failures')->count():0,
            ];
            // Atomic daily claim. At most one attempt per account/day, including ambiguous provider failures.
            $claimed=DB::table('nexora_admin_preferences')->where('user_id',$user->id)
                ->where('email_devices',$pref->email_devices)->where('email_permissions',$pref->email_permissions)->where('email_failures',$pref->email_failures)
                ->where(function($q)use($day){$q->whereNull('last_digest_date')->orWhere('last_digest_date','<',$day);})
                ->update(['last_digest_date'=>$day,'updated_at'=>now()]);
            if (!$claimed || array_sum($counts)===0) continue;
            $lines=["Resumen de seguridad de Nexora Studio — {$day}"];
            foreach($counts as $label=>$count){if($count>0)$lines[]=$label.': '.$count;}
            $lines[]='Consulta el Centro de seguridad desde tu acceso habitual. Nexora nunca solicita contraseñas ni códigos por correo.';
            try{
                $response=Http::acceptJson()->withHeaders(['api-key'=>$key])->connectTimeout(3)->timeout(10)
                    ->post(rtrim((string)config('services.brevo.api_url','https://api.brevo.com/v3'),'/').'/smtp/email',[
                        'sender'=>['email'=>$from,'name'=>'Nexora Studio'],
                        'to'=>[['email'=>$user->correo]],'subject'=>'Resumen de seguridad de Nexora Studio',
                        'textContent'=>implode("\n\n",$lines),
                    ]);
                if($response->successful())++$sent;
                else logger()->warning('Nexora security digest delivery rejected.',['status'=>$response->status()]);
            }catch(\Throwable){logger()->warning('Nexora security digest delivery unavailable.');}
        }
        return $sent;
    }
}
