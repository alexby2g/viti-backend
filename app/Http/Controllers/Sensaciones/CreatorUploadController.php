<?php
namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CreatorUploadController extends Controller
{
    private const TABLE='nexora_creator_uploads';
    private const PROPOSALS='nexora_community_proposals';
    private const ASSETS='nexora_community_assets';

    public static function available(): bool {
        return CommunityAssetController::available()
            && config('sensaciones.creator_profiles_enabled') && config('sensaciones.creator_access_enabled')
            && config('sensaciones.creator_uploads_enabled')
            && Schema::hasTable(self::TABLE) && Schema::hasTable('nexora_creator_submissions')
            && Schema::hasTable('nexora_creator_access') && Schema::hasTable('nexora_creator_profiles');
    }

    public static function present($row): ?array {
        if(!$row)return null;
        return ['id'=>(int)$row->id,'status'=>$row->status,'bytes'=>(int)$row->bytes,'kind'=>$row->kind];
    }

    public static function forProposals($ids) {
        return DB::table(self::TABLE)->whereIn('proposal_id',$ids)->get()->keyBy('proposal_id');
    }

    private function ownedPending(int $profileId,int $proposalId) {
        abort_unless(DB::table('nexora_creator_submissions')->where('profile_id',$profileId)->where('proposal_id',$proposalId)->exists(),404);
        $proposal=DB::table(self::PROPOSALS)->where('id',$proposalId)->lockForUpdate()->first();
        abort_unless($proposal,404);
        abort_unless($proposal->status==='pending',409,'Solo se adjuntan archivos a propuestas pendientes.');
        abort_if(DB::table(self::TABLE)->where('proposal_id',$proposalId)->exists()
            || DB::table(self::ASSETS)->where('proposal_id',$proposalId)->exists(),409,'Ya existe un archivo para la propuesta.');
        return $proposal;
    }

    public function store(Request $request,int $id) {
        abort_unless(self::available(),404);
        $auth=app(CreatorAccessController::class);
        $profile=$auth->access($request);
        abort_unless(DB::table('nexora_creator_submissions')->where('profile_id',$profile->id)->where('proposal_id',$id)->exists(),404);
        $request->validate(['file'=>'required|file|mimes:jpg,jpeg,png,webp,mp4,webm|max:3072','rights'=>'accepted']);
        $file=$request->file('file');
        $mime=$file->getMimeType();
        $types=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','video/mp4'=>'mp4','video/webm'=>'webm'];
        abort_unless(isset($types[$mime])&&$file->getSize()>0,422,'Formato o archivo no admitido.');
        $kind=str_starts_with($mime,'image/')?'photo':'video';
        abort_if(app()->isProduction()&&config('filesystems.disks.private_uploads.driver')!=='s3',503,'Almacenamiento persistente no disponible.');
        $disk=Storage::disk('private_uploads');
        $path=null;
        try {
            $uploadId=DB::transaction(function()use($auth,$request,$id,$file,$mime,$kind,$types,$disk,&$path){
                $profile=$auth->access($request,true);
                $proposal=$this->ownedPending((int)$profile->id,$id);
                abort_unless($proposal->kind==='design'?$kind==='photo':$proposal->kind===$kind,422,'El tipo de archivo no coincide con la propuesta.');
                if(Schema::hasTable('nexora_creator_cloud_tickets')){
                    abort_if(DB::table('nexora_creator_cloud_tickets')->where('proposal_id',$id)->whereNull('upload_id')->where('expires_at','>',now())->exists(),409,'Existe una reserva de carga en la nube.');
                }
                CreatorCloudController::enforceQuota((int)$profile->id,(int)$file->getSize());
                $path=$disk->putFileAs('nexora/community/staged',$file,Str::uuid().'.'.$types[$mime]);
                abort_unless($path,503,'No se pudo guardar el archivo.');
                return DB::table(self::TABLE)->insertGetId([
                    'proposal_id'=>$id,'profile_id'=>$profile->id,'path'=>$path,'mime'=>$mime,'kind'=>$kind,
                    'bytes'=>$file->getSize(),'status'=>'pending','consented_at'=>now(),'created_at'=>now(),'updated_at'=>now(),
                ]);
            });
        }catch(\Throwable $e){
            if($path){try{$disk->delete($path);}catch(\Throwable $cleanup){report($cleanup);}}
            throw $e;
        }
        return response()->json(self::present(DB::table(self::TABLE)->find($uploadId)),201)->header('Cache-Control','private, no-store');
    }

    public function preview(int $id) {
        abort_unless(self::available(),404);
        $row=DB::table(self::TABLE)->where('status','pending')->find($id);
        abort_unless($row,404);
        $disk=Storage::disk('private_uploads');
        if(config('filesystems.disks.private_uploads.driver')==='s3'){
            return redirect()->away($disk->temporaryUrl($row->path,now()->addMinutes(2),[
                'ResponseContentType'=>$row->mime,'ResponseContentDisposition'=>'attachment',
            ]))->header('Cache-Control','private, no-store');
        }
        abort_unless($disk->exists($row->path),404);
        return $disk->download($row->path,'revision-archivo.'.$this->extension($row->mime),[
            'Content-Type'=>$row->mime,'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff',
        ]);
    }

    private function extension(string $mime): string {
        return ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','video/mp4'=>'mp4','video/webm'=>'webm'][$mime]??'bin';
    }

    public function review(Request $request,int $id) {
        abort_unless(self::available(),404);
        $data=$request->validate(['status'=>'required|in:accepted,rejected','rights'=>'accepted_if:status,accepted']);
        $row=DB::table(self::TABLE)->find($id);
        abort_unless($row,404);
        $result=DB::transaction(function()use($request,$id,$row,$data){
            $proposal=DB::table(self::PROPOSALS)->where('id',$row->proposal_id)->lockForUpdate()->first();
            $current=DB::table(self::TABLE)->where('id',$id)->lockForUpdate()->first();
            abort_unless($proposal&&$current&&$current->status==='pending',409,'El archivo ya fue revisado.');
            if($data['status']==='accepted'){
                abort_if($proposal->status==='rejected',409,'La propuesta está rechazada.');
                abort_if(DB::table(self::ASSETS)->where('proposal_id',$proposal->id)->exists(),409,'La propuesta ya tiene otro archivo.');
                DB::table(self::ASSETS)->insert([
                    'proposal_id'=>$proposal->id,'kind'=>$current->kind,'mime'=>$current->mime,'path'=>$current->path,
                    'visible'=>false,'authorized_by'=>$request->user()->getAuthIdentifier(),'authorized_at'=>now(),
                    'created_at'=>now(),'updated_at'=>now(),
                ]);
            }
            DB::table(self::TABLE)->where('id',$id)->update(['status'=>$data['status'],'reviewed_by'=>$request->user()->getAuthIdentifier(),'reviewed_at'=>now(),'updated_at'=>now()]);
            return self::present(DB::table(self::TABLE)->find($id));
        });
        return response()->json($result)->header('Cache-Control','private, no-store');
    }
}
