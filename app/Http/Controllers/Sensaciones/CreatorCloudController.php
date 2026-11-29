<?php
namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Carbon\Carbon;

class CreatorCloudController extends Controller
{
    private const TABLE='nexora_creator_cloud_tickets';
    private const TYPES=['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','video/mp4'=>'mp4','video/webm'=>'webm'];
    private const QUOTA=314572800;

    public static function available(): bool {
        return CreatorUploadController::available() && config('sensaciones.creator_cloud_enabled')
            && config('filesystems.disks.private_uploads.driver')==='s3' && Schema::hasTable(self::TABLE);
    }

    public static function limits(): array {
        return ['enabled'=>self::available(),'photo_bytes'=>15728640,'video_bytes'=>104857600,'quota_bytes'=>self::QUOTA];
    }

    public static function enforceQuota(int $profileId,int $bytes): void {
        $uploads=DB::table('nexora_creator_uploads')->where('profile_id',$profileId);
        $count=$uploads->count();$used=(int)$uploads->sum('bytes');
        if(Schema::hasTable(self::TABLE)){
            $active=DB::table(self::TABLE)->where('profile_id',$profileId)->whereNull('upload_id')->where('expires_at','>',now());
            $count+=$active->count();$used+=(int)$active->sum('bytes');
        }
        abort_if($count>=20||$used+$bytes>self::QUOTA,409,'Cuota del piloto alcanzada (20 archivos o 300 MiB).');
    }

    private function disk() {
        abort_unless(self::available(),404);
        return Storage::build(array_merge(config('filesystems.disks.private_uploads'),[
            'request_checksum_calculation'=>'when_required','response_checksum_validation'=>'when_required',
        ]));
    }

    private function pending(int $profile,int $proposal) {
        abort_unless(DB::table('nexora_creator_submissions')->where('profile_id',$profile)->where('proposal_id',$proposal)->exists(),404);
        $row=DB::table('nexora_community_proposals')->where('id',$proposal)->lockForUpdate()->first();
        abort_unless($row&&$row->status==='pending',409,'La propuesta debe estar pendiente.');
        abort_if(DB::table('nexora_creator_uploads')->where('proposal_id',$proposal)->exists()
            ||DB::table('nexora_community_assets')->where('proposal_id',$proposal)->exists(),409,'La propuesta ya tiene archivo.');
        return $row;
    }

    public function begin(Request $request,int $id) {
        $disk=$this->disk();
        $auth=app(CreatorAccessController::class);$auth->access($request);
        $d=$request->validate(['mime'=>'required|in:'.implode(',',array_keys(self::TYPES)),
            'bytes'=>'required|integer|min:3145729|max:104857600','rights'=>'accepted']);
        $kind=str_starts_with($d['mime'],'image/')?'photo':'video';
        abort_if($kind==='photo'&&(int)$d['bytes']>15728640,422,'Máximo 15 MiB por foto.');
        $ticket=DB::transaction(function()use($auth,$request,$id,$d,$kind){
            $profile=$auth->access($request,true);
            $proposal=$this->pending((int)$profile->id,$id);
            abort_unless($proposal->kind==='design'?$kind==='photo':$proposal->kind===$kind,422,'Formato incompatible con la propuesta.');
            $existing=DB::table(self::TABLE)->where('profile_id',$profile->id)->where('proposal_id',$id)
                ->whereNull('upload_id')->where('expires_at','>',now())->first();
            if($existing){
                abort_unless($existing->mime===$d['mime']&&(int)$existing->bytes===(int)$d['bytes'],409,'Existe una reserva activa de otro tamaño o formato.');
                return $existing;
            }
            self::enforceQuota((int)$profile->id,(int)$d['bytes']);
            $ticket=(string)Str::uuid();
            DB::table(self::TABLE)->insert(['id'=>$ticket,'profile_id'=>$profile->id,'proposal_id'=>$id,
                'mime'=>$d['mime'],'bytes'=>$d['bytes'],'expires_at'=>now()->addMinutes(30),'created_at'=>now(),'updated_at'=>now()]);
            return DB::table(self::TABLE)->find($ticket);
        });
        $client=$disk->getClient();
        $signed=$client->createPresignedRequest($client->getCommand('PutObject',[
            'Bucket'=>config('filesystems.disks.private_uploads.bucket'),
            'Key'=>'nexora/community/cloud-incoming/'.$ticket->id,
            'ContentType'=>$ticket->mime,'ContentLength'=>(int)$ticket->bytes,
        ]),Carbon::parse($ticket->expires_at));
        parse_str($signed->getUri()->getQuery(),$query);
        $signedHeaders=explode(';',strtolower((string)($query['X-Amz-SignedHeaders']??'')));
        // Fail closed if the provider cannot bind size and MIME to the signature.
        abort_unless(in_array('content-length',$signedHeaders,true)&&in_array('content-type',$signedHeaders,true),503,'El proveedor no garantiza el tamaño y formato de la URL firmada.');
        $headers=['Content-Type'=>$ticket->mime];
        foreach($signed->getHeaders() as $name=>$values){
            if(in_array(strtolower($name),['host','content-length','content-type'],true))continue;
            $headers[$name]=implode(', ',$values);
        }
        return response()->json(['id'=>$ticket->id,'url'=>(string)$signed->getUri(),'headers'=>$headers,
            'expires_at'=>Carbon::parse($ticket->expires_at)->toIso8601String()])->header('Cache-Control','private, no-store');
    }

    public static function validHeader(string $mime,string $bytes): bool {
        return match($mime){
            'image/jpeg'=>str_starts_with($bytes,"\xff\xd8\xff"),
            'image/png'=>str_starts_with($bytes,"\x89PNG\r\n\x1a\n"),
            'image/webp'=>substr($bytes,0,4)==='RIFF'&&substr($bytes,8,4)==='WEBP',
            'video/mp4'=>substr($bytes,4,4)==='ftyp',
            'video/webm'=>str_starts_with($bytes,"\x1a\x45\xdf\xa3")&&str_contains($bytes,'webm'),
            default=>false,
        };
    }

    public function finish(Request $request,string $id) {
        $disk=$this->disk();$auth=app(CreatorAccessController::class);
        $auth->access($request);$target=null;
        try {
            $result=DB::transaction(function()use($request,$id,$disk,$auth,&$target){
                $profile=$auth->access($request,true);
                $ticket=DB::table(self::TABLE)->where('profile_id',$profile->id)->where('id',$id)->lockForUpdate()->first();
                abort_unless($ticket,404);
                if($ticket->upload_id){
                    $upload=DB::table('nexora_creator_uploads')->find($ticket->upload_id);
                    abort_unless($upload,409,'La carga ya no está disponible.');
                    return CreatorUploadController::present($upload);
                }
                abort_if(Carbon::parse($ticket->expires_at)->isPast(),409,'La reserva venció.');
                $this->pending((int)$profile->id,(int)$ticket->proposal_id);
                $source='nexora/community/cloud-incoming/'.$ticket->id;
                abort_unless($disk->exists($source)&&(int)$disk->size($source)===(int)$ticket->bytes,422,'Transferencia incompleta.');
                $target='nexora/community/staged/'.Str::uuid().'.'.self::TYPES[$ticket->mime];
                $bucket=config('filesystems.disks.private_uploads.bucket');
                $client=$disk->getClient();
                $client->copyObject(['Bucket'=>$bucket,'Key'=>$target,'CopySource'=>$bucket.'/'.$source,
                    'MetadataDirective'=>'REPLACE','ContentType'=>$ticket->mime]);
                abort_unless((int)$disk->size($target)===(int)$ticket->bytes,422,'Tamaño final incorrecto.');
                $head=$client->getObject(['Bucket'=>$bucket,'Key'=>$target,'Range'=>'bytes=0-4095']);
                abort_unless(self::validHeader($ticket->mime,(string)$head['Body']),422,'Encabezado de archivo no válido.');
                $upload=DB::table('nexora_creator_uploads')->insertGetId([
                    'proposal_id'=>$ticket->proposal_id,'profile_id'=>$profile->id,'path'=>$target,
                    'mime'=>$ticket->mime,'kind'=>str_starts_with($ticket->mime,'image/')?'photo':'video',
                    'bytes'=>$ticket->bytes,'status'=>'pending','consented_at'=>$ticket->created_at,'created_at'=>now(),'updated_at'=>now()]);
                DB::table(self::TABLE)->where('id',$id)->update(['upload_id'=>$upload,'updated_at'=>now()]);
                return CreatorUploadController::present(DB::table('nexora_creator_uploads')->find($upload));
            });
        }catch(\Throwable $e){
            if($target){try{$disk->delete($target);}catch(\Throwable $cleanup){report($cleanup);}}
            throw $e;
        }
        try{$disk->delete('nexora/community/cloud-incoming/'.$id);}catch(\Throwable $cleanup){report($cleanup);}
        return response()->json($result)->header('Cache-Control','private, no-store');
    }
}
