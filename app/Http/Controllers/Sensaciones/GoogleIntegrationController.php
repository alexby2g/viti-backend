<?php

namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use App\Models\Usuario;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Contracts\Encryption\DecryptException;

class GoogleIntegrationController extends Controller
{
    private function account(Request $request): int
    {
        abort_unless(config('sensaciones.enabled'),404);
        $user=$request->user();
        abort_unless($user instanceof Usuario && $user->isSuperAdmin() && $user->estado==='activo' && (int)$user->getKey()>0,403);
        return (int)$user->getKey();
    }

    private function reply(array $data, int $status=200): JsonResponse
    {
        return response()->json($data,$status)->header('Cache-Control','private, no-store, max-age=0')->header('Pragma','no-cache');
    }

    private function ready(): bool
    {
        return Schema::hasTable('nexora_google_integrations');
    }

    private function row(int $id)
    {
        return DB::table('nexora_google_integrations')->where('usuario_id',$id)->first();
    }

    public function status(Request $request): JsonResponse
    {
        $id=$this->account($request);
        if(!$this->ready())return $this->reply(['available'=>false,'configured'=>false,'updated_at'=>null]);
        $row=$this->row($id);
        return $this->reply(['available'=>true,'configured'=>$row!==null,'updated_at'=>$row?->updated_at]);
    }

    public function save(Request $request): JsonResponse
    {
        $id=$this->account($request);
        if(!$this->ready())return $this->reply(['message'=>'El almacenamiento de integraciones aún no está habilitado.'],503);
        $key=$request->input('api_key');
        if(!is_string($key)||!preg_match('/^[A-Za-z0-9_-]{20,128}$/D',$key))return $this->reply(['message'=>'Introduce una clave de navegador válida.'],422);
        $encrypted=Crypt::encryptString($key);
        DB::table('nexora_google_integrations')->upsert([['usuario_id'=>$id,'encrypted_browser_key'=>$encrypted,'created_at'=>now(),'updated_at'=>now()]],['usuario_id'],['encrypted_browser_key','updated_at']);
        app(\App\Services\Sensaciones\StudioActivityService::class)->record($request,'nexora_google_key_saved','Se guardó la configuración de Google del administrador.');
        return $this->status($request);
    }

    // The restricted browser key must reach the authenticated browser to use the
    // existing HTTP-referrer restriction. Never expose it through public settings.
    public function session(Request $request): JsonResponse
    {
        $id=$this->account($request);
        if(!$this->ready())return $this->reply(['message'=>'Configuración permanente no disponible.'],503);
        $row=$this->row($id);
        if(!$row)return $this->reply(['configured'=>false]);
        try{$key=Crypt::decryptString($row->encrypted_browser_key);}
        catch(DecryptException){return $this->reply(['message'=>'No se pudo recuperar la clave. Sustitúyela en Integraciones.'],409);}
        return $this->reply(['configured'=>true,'api_key'=>$key]);
    }

    public function remove(Request $request): JsonResponse
    {
        $id=$this->account($request);
        if(!$this->ready())return $this->reply(['message'=>'Configuración permanente no disponible.'],503);
        DB::table('nexora_google_integrations')->where('usuario_id',$id)->delete();
        app(\App\Services\Sensaciones\StudioActivityService::class)->record($request,'nexora_google_key_removed','Se retiró la configuración de Google del administrador.');
        return $this->status($request);
    }
}
