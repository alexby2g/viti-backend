<?php

namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use App\Support\Audit;
use App\Services\Sensaciones\MediaTrashService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class MediaController extends Controller
{
    private function enabled(): void {
        abort_unless(config('sensaciones.enabled'), 404);
    }

    private function item($row): array {
        return [
            'id' => $row->id, 'title' => $row->title,
            'description' => $row->description, 'kind' => $row->kind,
            'published' => (bool) $row->published,
            'url' => '/api/v1/sensaciones/media/'.$row->id.'/file',
            'playback_qualities' => \App\Services\Sensaciones\PlaybackRenditions::qualities($row),
            'poster_url' => !empty($row->poster_path) ? '/api/v1/sensaciones/media/'.$row->id.'/poster' : null,
        ];
    }

    public function index(?Request $request=null) {
        $this->enabled();
        $filters=($request ?? request())->validate(['q'=>'nullable|string|max:100','kind'=>'nullable|in:photo,video']);
        $query=DB::table('sensaciones_media')->where('published',true)->whereNull('deleted_at');
        if(!empty($filters['q'])) $query->whereRaw('LOWER(title) LIKE ?', ['%'.mb_strtolower($filters['q']).'%']);
        if(!empty($filters['kind'])) $query->where('kind',$filters['kind']);
        return response()->json($query->latest('id')->paginate(24)->through(fn ($row) => $this->item($row)));
    }

    public function studio(Request $request) {
        $this->enabled();
        $filters=$request->validate(['q'=>'nullable|string|max:100','kind'=>'nullable|in:photo,video','status'=>'nullable|in:published,draft']);
        $query=DB::table('sensaciones_media')->whereNull('deleted_at');
        if(!empty($filters['q'])) $query->whereRaw('LOWER(title) LIKE ?', ['%'.mb_strtolower($filters['q']).'%']);
        if(!empty($filters['kind'])) $query->where('kind',$filters['kind']);
        if(!empty($filters['status'])) $query->where('published',$filters['status']==='published');
        return response()->json($query->latest('id')->paginate(24)->through(fn ($row) => $this->item($row)));
    }

    public function edit(Request $request,int $id) {
        $this->enabled();
        $data=$request->validate(['title'=>'required|string|max:150','description'=>'nullable|string|max:2000']);
        $before=DB::table('sensaciones_media')->where('id',$id)->whereNull('deleted_at')->first();
        abort_unless($before,404);
        $description=$data['description']??null;
        $changed=[];
        if((string)$before->title!==$data['title'])$changed[]='title';
        if((string)($before->description??'')!==(string)($description??''))$changed[]='description';
        DB::table('sensaciones_media')->where('id',$id)->update(['title'=>$data['title'],'description'=>$description,'updated_at'=>now()]);
        if($changed){
            app(\App\Services\Sensaciones\StudioActivityService::class)->record(
                $request,'nexora_media_updated','Se modificó «'.$data['title'].'».',
                ['media_id'=>$id,'title'=>$data['title'],'kind'=>$before->kind,'changed_fields'=>$changed]
            );
        }
        return response()->json($this->item(DB::table('sensaciones_media')->find($id)));
    }

    public function store(Request $request) {
        $this->enabled();
        $data = $request->validate([
            'title' => 'required|string|max:150',
            'description' => 'nullable|string|max:2000',
            'file' => 'required|file|mimes:jpg,jpeg,png,webp,mp4,webm|max:3072',
        ]);
        $file = $request->file('file');
        $mime = $file->getMimeType();
        $allowed = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','video/mp4'=>'mp4','video/webm'=>'webm'];
        if (!isset($allowed[$mime])) {
            throw ValidationException::withMessages(['file'=>'Formato no admitido.']);
        }
        $disk = Storage::disk('private_uploads');
        abort_if(app()->isProduction() && config('filesystems.disks.private_uploads.driver') !== 's3', 503, 'Configura almacenamiento persistente antes de subir archivos.');
        $path = $disk->putFileAs('sensaciones/media', $file, Str::uuid().'.'.$allowed[$mime]);
        abort_unless($path, 503, 'No se pudo guardar el archivo.');
        try {
            $id = DB::table('sensaciones_media')->insertGetId([
                'usuario_id'=>$request->user()->id, 'title'=>$data['title'],
                'description'=>$data['description'] ?? null,
                'kind'=>str_starts_with($mime, 'image/') ? 'photo' : 'video',
                'path'=>$path, 'mime'=>$mime, 'published'=>false,
                'created_at'=>now(), 'updated_at'=>now(),
            ]);
        } catch (\Throwable $e) {
            try { $disk->delete($path); } catch (\Throwable $cleanup) { report($cleanup); }
            throw $e;
        }
        app(\App\Services\Sensaciones\StudioActivityService::class)->record(
            $request,'nexora_media_created','Se subió «'.$data['title'].'» como borrador.',
            ['media_id'=>$id,'title'=>$data['title'],'kind'=>str_starts_with($mime,'image/')?'photo':'video']
        );
        return response()->json($this->item(DB::table('sensaciones_media')->find($id)), 201);
    }

    public function publish(Request $request, int $id) {
        $this->enabled();
        $data = $request->validate(['published'=>'required|boolean']);
        $before=DB::table('sensaciones_media')->where('id',$id)->whereNull('deleted_at')->first();
        abort_unless($before,404);
        if (!$data['published']) {
            $row=DB::table('sensaciones_settings')->find(1);
            $settings=$row?(json_decode($row->settings,true)?:[]):[];
            abort_if(!empty($settings['watermark']) && (int)($settings['logo_id']??0)===$id,409,'Desactiva la marca de agua o selecciona otro logotipo antes de retirar este archivo.');
        }
        DB::table('sensaciones_media')->where('id',$id)->update(['published'=>$data['published'],'updated_at'=>now()]);
        if((bool)$before->published!==(bool)$data['published']){
            $action=$data['published']?'nexora_media_published':'nexora_media_unpublished';
            $verb=$data['published']?'publicó':'retiró';
            app(\App\Services\Sensaciones\StudioActivityService::class)->record(
                $request,$action,'Se '.$verb.' «'.$before->title.'».',
                ['media_id'=>$id,'title'=>$before->title,'kind'=>$before->kind]
            );
        }
        return response()->json($this->item(DB::table('sensaciones_media')->find($id)));
    }

    private function auditDeletion(Request $request,string $action,int $id,array $details=[]): void {
        if(!Schema::hasTable('auditoria')) return;
        try {
            Audit::log($request,$action,null,'Operación de eliminación de contenido audiovisual.',['media_id'=>$id]+$details);
        } catch(\Throwable $e) {
            report($e);
        }
    }

    private function managedPath(string $path,string $prefix): bool {
        return str_starts_with($path,$prefix)
            && !str_contains($path,chr(92))
            && !in_array('..',explode('/',$path),true);
    }

    private function ensureMediaIsUnreferenced(int $id): void {
        if(Schema::hasTable('sensaciones_settings')) {
            $row=DB::table('sensaciones_settings')->find(1);
            if($row) {
                $settings=json_decode($row->settings,true);
                abort_unless(is_array($settings),503,'No se pudieron comprobar las referencias de identidad visual.');
                abort_if((int)($settings['logo_id']??0)===$id || (int)($settings['intro_id']??0)===$id,
                    409,'Este contenido está utilizado como logotipo o video de presentación. Cámbialo primero en Identidad visual.');
            }
        }
        if(Schema::hasTable('sensaciones_collections')) {
            foreach(DB::table('sensaciones_collections')->get(['id','title','media_ids','cover_id']) as $collection) {
                $ids=json_decode($collection->media_ids,true);
                abort_unless(is_array($ids),503,'No se pudieron comprobar las referencias de álbumes y proyectos.');
                $contains=in_array($id,array_map('intval',$ids),true) || (int)($collection->cover_id??0)===$id;
                abort_if($contains,409,'Este contenido pertenece a «'.$collection->title.'». Retíralo primero de ese álbum o proyecto.');
            }
        }
    }

    public function destroy(Request $request,int $id) {
        $this->enabled();
        $data=$request->validate(['current_password'=>'required|string|max:255']);
        $user=$request->user();
        if(!$user || !Hash::check($data['current_password'],(string)$user->getAuthPassword())) {
            $this->auditDeletion($request,'nexora_media_delete_rejected',$id,['reason'=>'invalid_current_password']);
            throw ValidationException::withMessages(['current_password'=>'La contraseña actual no es correcta.']);
        }

        abort_if(app()->isProduction() && config('filesystems.disks.private_uploads.driver')!=='s3',
            503,'No se puede enviar contenido a la papelera sin almacenamiento privado persistente.');
        $trashed=DB::transaction(function() use($id,$user) {
            $row=DB::table('sensaciones_media')->where('id',$id)->lockForUpdate()->first();
            abort_unless($row,404);
            abort_if(!empty($row->deleted_at),409,'Este contenido ya se encuentra en la papelera.');
            $this->ensureMediaIsUnreferenced($id);
            $mediaPath=(string)$row->path;
            abort_unless($this->managedPath($mediaPath,'sensaciones/media/') || $this->managedPath($mediaPath,'sensaciones/imports/'),
                409,'La ubicación de este contenido no pertenece al almacenamiento audiovisual administrado. No se movió nada.');
            if(!empty($row->poster_path)) abort_unless($this->managedPath((string)$row->poster_path,'sensaciones/posters/'),
                409,'La ubicación de la portada no es válida. No se movió nada.');
            $now=now();
            DB::table('sensaciones_media')->where('id',$id)->update([
                'deleted_at'=>$now,
                'deleted_by'=>$user->id,
                'updated_at'=>$now,
            ]);
            return ['kind'=>$row->kind,'title'=>$row->title,'published'=>(bool)$row->published,'deleted_by'=>(int)$user->id];
        });

        $this->auditDeletion($request,'nexora_media_trashed',$id,$trashed);
        return response()->json([
            'message'=>'Contenido movido a la papelera. Puedes restaurarlo durante 7 días.',
            'id'=>$id,
            'expires_at'=>now()->addDays(MediaTrashService::RETENTION_DAYS)->toIso8601String(),
        ]);
    }

    public function trash(Request $request,MediaTrashService $trashService) {
        $this->enabled();
        abort_unless(Schema::hasColumn('sensaciones_media','deleted_at'),503,'La papelera todavía no está disponible.');
        // Respaldo oportunista: Render Free puede suspender el contenedor y retrasar el scheduler.
        $trashService->purgeExpired();
        $filters=$request->validate(['q'=>'nullable|string|max:100','kind'=>'nullable|in:photo,video']);
        $query=DB::table('sensaciones_media as media')->whereNotNull('media.deleted_at');
        if(Schema::hasTable('usuarios')) {
            $query->leftJoin('usuarios as deleter','deleter.id','=','media.deleted_by')
                ->addSelect('media.*','deleter.nombre as deleted_by_nombre','deleter.apellido as deleted_by_apellido','deleter.usuario as deleted_by_usuario');
        } else {
            $query->select('media.*');
        }
        if(!empty($filters['q'])) $query->whereRaw('LOWER(media.title) LIKE ?', ['%'.mb_strtolower($filters['q']).'%']);
        if(!empty($filters['kind'])) $query->where('media.kind',$filters['kind']);

        return response()->json($query->orderByDesc('media.deleted_at')->paginate(24)->through(function($row) {
            $deletedAt=\Illuminate\Support\Carbon::parse($row->deleted_at);
            $deletedByName=trim(($row->deleted_by_nombre??'').' '.($row->deleted_by_apellido??''));
            if($deletedByName==='') $deletedByName=$row->deleted_by_usuario??null;
            return $this->item($row)+[
                'deleted_at'=>$deletedAt->toIso8601String(),
                'expires_at'=>$deletedAt->copy()->addDays(MediaTrashService::RETENTION_DAYS)->toIso8601String(),
                'deleted_by'=>$row->deleted_by ? (int)$row->deleted_by : null,
                'deleted_by_name'=>$deletedByName ?: null,
            ];
        }))->header('Cache-Control','private, no-store');
    }

    public function restore(Request $request,int $id) {
        $this->enabled();
        $restored=DB::transaction(function() use($id) {
            $row=DB::table('sensaciones_media')->where('id',$id)->whereNotNull('deleted_at')->lockForUpdate()->first();
            abort_unless($row,404);
            abort_if(\Illuminate\Support\Carbon::parse($row->deleted_at)->lte(now()->subDays(MediaTrashService::RETENTION_DAYS)),410,
                'El plazo de recuperación de 7 días ha vencido. El contenido está pendiente de eliminación definitiva.');
            abort_if(app()->isProduction() && config('filesystems.disks.private_uploads.driver')!=='s3',
                503,'El almacenamiento privado persistente no está disponible.');
            $path=(string)$row->path;
            abort_unless(
                $this->managedPath($path,'sensaciones/media/') || $this->managedPath($path,'sensaciones/imports/'),
                409,'La ubicación del archivo no pertenece al almacenamiento audiovisual administrado.'
            );
            $disk=Storage::disk('private_uploads');
            abort_unless($disk->exists($path),409,'No se puede restaurar: el archivo original no está disponible.');
            $updates=['deleted_at'=>null,'deleted_by'=>null,'updated_at'=>now()];
            if(!empty($row->poster_path) && (!$this->managedPath((string)$row->poster_path,'sensaciones/posters/') || !$disk->exists($row->poster_path))) {
                $updates['poster_path']=null;
                $updates['poster_mime']=null;
            }
            DB::table('sensaciones_media')->where('id',$id)->update($updates);
            return ['kind'=>$row->kind,'title'=>$row->title,'published'=>(bool)$row->published,'deleted_by'=>$row->deleted_by];
        });

        $this->auditDeletion($request,'nexora_media_restored',$id,$restored);
        return response()->json(['message'=>'Contenido restaurado correctamente.','id'=>$id]);
    }

    public function emptyTrash(Request $request,MediaTrashService $trashService) {
        $this->enabled();
        $data=$request->validate(['current_password'=>'required|string|max:255']);
        $user=$request->user();
        if(!$user || !Hash::check($data['current_password'],(string)$user->getAuthPassword())) {
            $this->auditDeletion($request,'nexora_media_trash_empty_rejected',0,['reason'=>'invalid_current_password']);
            throw ValidationException::withMessages(['current_password'=>'La contraseña actual no es correcta.']);
        }

        $result=$trashService->emptyTrash();
        $this->auditDeletion($request,'nexora_media_trash_emptied',0,[
            'deleted_count'=>$result['deleted_count'],
            'failed_count'=>$result['failed_count'],
        ]);
        return response()->json($result+[
            'message'=>$result['failed_count']>0
                ? 'La papelera se vació parcialmente. Los archivos no confirmados se conservaron para reintentar.'
                : 'La papelera se vació correctamente.',
        ]);
    }

    public function savePoster(Request $request,int $id) {
        $this->enabled();
        abort_unless(\Illuminate\Support\Facades\Schema::hasColumn('sensaciones_media','poster_path'),503,'La actualización de portadas aún no está disponible.');
        $row=DB::table('sensaciones_media')->where('kind','video')->whereNull('deleted_at')->find($id);
        abort_unless($row,404);
        $request->validate(['poster'=>'required|file|image|mimes:jpg,jpeg,png,webp|max:1024|dimensions:max_width=4096,max_height=4096']);
        $file=$request->file('poster');
        $mime=$file->getMimeType();
        $types=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp'];
        abort_unless(isset($types[$mime]),422,'Formato de portada no admitido.');
        abort_if(app()->isProduction() && config('filesystems.disks.private_uploads.driver')!=='s3',503,'Almacenamiento persistente no disponible.');
        $disk=Storage::disk('private_uploads');
        $path=$disk->putFileAs('sensaciones/posters',$file,Str::uuid().'.'.$types[$mime]);
        abort_unless($path,503,'No se pudo guardar la portada.');
        try {
            $old=DB::transaction(function()use($id,$path,$mime){
                $current=DB::table('sensaciones_media')->where('kind','video')->whereNull('deleted_at')->lockForUpdate()->find($id);
                abort_unless($current,404);
                DB::table('sensaciones_media')->where('id',$id)->update(['poster_path'=>$path,'poster_mime'=>$mime,'updated_at'=>now()]);
                return $current->poster_path;
            });
        } catch(\Throwable $e) {
            try{$disk->delete($path);}catch(\Throwable $cleanup){report($cleanup);}
            throw $e;
        }
        if($old && str_starts_with($old,'sensaciones/posters/')){
            try{$disk->delete($old);}catch(\Throwable $cleanup){report($cleanup);}
        }
        app(\App\Services\Sensaciones\StudioActivityService::class)->record(
            $request,'nexora_media_poster_updated','Se modificó la portada del video «'.$row->title.'».',
            ['media_id'=>$id,'title'=>$row->title,'kind'=>'video']
        );
        return response()->json($this->item(DB::table('sensaciones_media')->find($id)));
    }

    public function poster(Request $request,int $id) {
        $this->enabled();
        $row=DB::table('sensaciones_media')->where('kind','video')->whereNull('deleted_at')->find($id);
        abort_unless($row && !empty($row->poster_path) && ($row->published || $request->user('sanctum')?->isSuperAdmin()),404);
        $disk=Storage::disk('private_uploads');
        if(config('filesystems.disks.private_uploads.driver')==='s3'){
            return redirect()->away($disk->temporaryUrl($row->poster_path,now()->addMinutes(5),[
                'ResponseContentType'=>$row->poster_mime,'ResponseContentDisposition'=>'inline',
            ]))->header('Cache-Control','private, no-store');
        }
        abort_unless($disk->exists($row->poster_path),404);
        return response()->file($disk->path($row->poster_path),['Content-Type'=>$row->poster_mime,'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
    }

    public function file(Request $request, int $id) {
        $this->enabled();
        $row = DB::table('sensaciones_media')->whereNull('deleted_at')->find($id);
        abort_unless($row && ($row->published || $request->user('sanctum')?->isSuperAdmin()),404);
        if($request->query('quality')!==null){
            $quality=$request->query('quality');
            abort_unless(is_string($quality) && in_array($quality,['360','480','720','1080'],true) && config('sensaciones.playback_renditions_enabled'),404);
            try{$renditions=\App\Services\Sensaciones\PlaybackRenditions::paths($row);}catch(\RuntimeException $e){abort(404);}
            abort_unless(isset($renditions[(int)$quality]),404);
            $row->path=$renditions[(int)$quality];$row->mime='video/mp4';
        }else{
            $marked=app(\App\Services\Sensaciones\PhotoWatermark::class)->response($row);
            if($marked) return $marked;
        }
        $disk = Storage::disk('private_uploads');
        if (config('filesystems.disks.private_uploads.driver') === 's3') {
            return redirect()->away($disk->temporaryUrl($row->path, now()->addMinutes(5), [
                'ResponseContentType'=>$row->mime, 'ResponseContentDisposition'=>'inline',
            ]))->header('Cache-Control','private, no-store');
        }
        abort_unless($disk->exists($row->path),404);
        return response()->file($disk->path($row->path), [
            'Content-Type'=>$row->mime, 'Cache-Control'=>'private, no-store',
            'X-Content-Type-Options'=>'nosniff',
        ]);
    }
}
