<?php
namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CommunityAssetController extends Controller
{
    public static function available(): bool {
        return config('sensaciones.enabled') && config('sensaciones.community_enabled')
            && config('sensaciones.community_assets_enabled')
            && Schema::hasTable('nexora_community_proposals') && Schema::hasTable('nexora_community_assets');
    }

    public static function present($asset): ?array {
        if (!$asset) return null;
        return ['id'=>(int)$asset->id,'kind'=>$asset->kind,'visible'=>(bool)$asset->visible,
            'url'=>'/api/v1/sensaciones/community/assets/'.$asset->id.'/file'];
    }

    public function store(Request $request,int $id) {
        abort_unless(self::available(),404);
        $request->validate(['file'=>'required|file|mimes:jpg,jpeg,png,webp,mp4,webm|max:3072','rights'=>'accepted']);
        $proposal=DB::table('nexora_community_proposals')->find($id);
        abort_unless($proposal,404);
        abort_if($proposal->status==='rejected',409,'Revisa la propuesta antes de adjuntar material.');
        abort_if(DB::table('nexora_community_assets')->where('proposal_id',$id)->exists(),409,'La propuesta ya tiene material adjunto.');
        $file=$request->file('file');
        $mime=$file->getMimeType();
        $types=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','video/mp4'=>'mp4','video/webm'=>'webm'];
        abort_unless(isset($types[$mime]),422,'Formato no admitido.');
        $kind=str_starts_with($mime,'image/')?'photo':'video';
        abort_unless($proposal->kind==='design' ? $kind==='photo' : $proposal->kind===$kind,422,'El material no coincide con el tipo de propuesta.');
        abort_if(app()->isProduction()&&config('filesystems.disks.private_uploads.driver')!=='s3',503,'Almacenamiento persistente no disponible.');
        $disk=Storage::disk('private_uploads');
        $path=$disk->putFileAs('nexora/community',$file,Str::uuid().'.'.$types[$mime]);
        abort_unless($path,503,'No se pudo guardar el archivo.');
        try {
            $assetId=DB::table('nexora_community_assets')->insertGetId([
                'proposal_id'=>$id,'kind'=>$kind,'mime'=>$mime,'path'=>$path,'visible'=>false,
                'authorized_by'=>$request->user()->getAuthIdentifier(),'authorized_at'=>now(),
                'created_at'=>now(),'updated_at'=>now(),
            ]);
        } catch (\Throwable $e) {
            try { $disk->delete($path); } catch (\Throwable $cleanup) { report($cleanup); }
            throw $e;
        }
        return response()->json(self::present(DB::table('nexora_community_assets')->find($assetId)),201);
    }

    public function visibility(Request $request,int $id) {
        abort_unless(self::available(),404);
        $data=$request->validate(['visible'=>'required|boolean']);
        $asset=DB::table('nexora_community_assets')->find($id);
        abort_unless($asset,404);
        $result=DB::transaction(function()use($asset,$id,$data){
            $proposal=DB::table('nexora_community_proposals')->where('id',$asset->proposal_id)->lockForUpdate()->first();
            abort_if($data['visible']&&(!$proposal||$proposal->status!=='approved'),409,'Aprueba primero la ficha de la propuesta.');
            DB::table('nexora_community_assets')->where('id',$id)->update(['visible'=>$data['visible'],'updated_at'=>now()]);
            return self::present(DB::table('nexora_community_assets')->find($id));
        });
        return response()->json($result);
    }

    public function file(Request $request,int $id) {
        abort_unless(self::available(),404);
        $asset=DB::table('nexora_community_assets')->find($id);
        abort_unless($asset,404);
        $proposal=DB::table('nexora_community_proposals')->find($asset->proposal_id);
        abort_unless($proposal && (($asset->visible && $proposal->status==='approved') || $request->user('sanctum')?->isSuperAdmin()),404);
        $disk=Storage::disk('private_uploads');
        if(config('filesystems.disks.private_uploads.driver')==='s3'){
            return redirect()->away($disk->temporaryUrl($asset->path,now()->addMinutes(2),[
                'ResponseContentType'=>$asset->mime,'ResponseContentDisposition'=>'inline',
            ]))->header('Cache-Control','private, no-store');
        }
        abort_unless($disk->exists($asset->path),404);
        return response()->file($disk->path($asset->path),[
            'Content-Type'=>$asset->mime,'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff',
        ]);
    }
}
