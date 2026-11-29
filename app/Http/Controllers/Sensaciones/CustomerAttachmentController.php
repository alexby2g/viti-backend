<?php
namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CustomerAttachmentController extends Controller
{
    private const TABLE='nexora_customer_attachments';
    public const MAX_BYTES=104857600;
    public const PENDING_QUOTA=209715200;
    public const APPROVED_QUOTA=524288000;
    private const TYPES=[
        'image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp',
        'video/mp4'=>'mp4','video/webm'=>'webm','video/quicktime'=>'mov',
        'audio/mpeg'=>'mp3','audio/mp4'=>'m4a','audio/x-m4a'=>'m4a',
        'audio/wav'=>'wav','audio/x-wav'=>'wav','audio/vnd.wave'=>'wav',
        'audio/ogg'=>'ogg','audio/webm'=>'webm','application/ogg'=>'ogg',
        'audio/aac'=>'aac','application/pdf'=>'pdf',
    ];
    public static function available(): bool {
        return config('sensaciones.enabled')&&config('sensaciones.customer_inbox_enabled')
            &&config('sensaciones.customer_attachments_enabled')&&Schema::hasTable(self::TABLE)
            &&Schema::hasTable('nexora_customer_threads')&&Schema::hasTable('nexora_customers')
            &&(!app()->isProduction()||config('filesystems.disks.private_uploads.driver')==='s3');
    }
    public static function metadata(int $threadId): array {
        if(!self::available())return [];
        return DB::table(self::TABLE)->where('thread_id',$threadId)
            ->select('id','name','mime','bytes','created_at')->orderBy('id')->get()->all();
    }
    public function store(Request $request,int $id) {
        abort_unless(self::available(),404);
        $auth=app(CustomerInboxController::class);
        $owner=$auth->customer($request);
        abort_unless(DB::table('nexora_customer_threads')->where('customer_id',$owner->id)->where('id',$id)->exists(),404);
        $data=$request->validate(['file'=>'required|file|max:'.(self::MAX_BYTES/1024),'request_id'=>'required|uuid','rights'=>'accepted']);
        $file=$request->file('file');$mime=$file->getMimeType();$bytes=$file->getSize();
        abort_unless(isset(self::TYPES[$mime])&&$bytes>0,422,'Formato de archivo no admitido.');
        $name=mb_substr(preg_replace('/[\x00-\x1f\x7f\/\\\\]+/u','_', $file->getClientOriginalName())?:'archivo',0,180);
        $stem=mb_substr(pathinfo($name,PATHINFO_FILENAME),0,160);
        $name=($stem!==''?$stem:'archivo').'.'.self::TYPES[$mime];
        $disk=Storage::disk('private_uploads');$path=null;
        try{
            $record=DB::transaction(function()use($auth,$request,$id,$data,$file,$mime,$bytes,$name,$disk,&$path){
                $owner=$auth->customer($request,true);
                $thread=DB::table('nexora_customer_threads')->where('customer_id',$owner->id)->where('id',$id)->lockForUpdate()->first();
                abort_unless($thread,404);
                $existing=DB::table(self::TABLE)->where('request_id',$data['request_id'])->first();
                if($existing){
                    abort_unless((int)$existing->thread_id===$id&&(int)$existing->customer_id===(int)$owner->id,409);
                    return $existing;
                }
                abort_unless($thread->status==='open',409,'La solicitud está cerrada.');
                $quota=DB::table(self::TABLE)->where('customer_id',$owner->id);
                abort_if($quota->count()>=($owner->status==='pending'?5:20)||(int)$quota->sum('bytes')+$bytes>($owner->status==='pending'?self::PENDING_QUOTA:self::APPROVED_QUOTA),409,'Cuota de archivos alcanzada. Contacta al estudio.');
                $path=$disk->putFileAs('nexora/customer-private',$file,Str::uuid().'.'.self::TYPES[$mime]);
                abort_unless($path,503,'No se pudo guardar el archivo.');
                $now=now();$fileId=DB::table(self::TABLE)->insertGetId([
                    'thread_id'=>$id,'customer_id'=>$owner->id,'request_id'=>$data['request_id'],'name'=>$name,
                    'mime'=>$mime,'path'=>$path,'bytes'=>$bytes,'created_at'=>$now,'updated_at'=>$now,
                ]);
                DB::table('nexora_customer_threads')->where('id',$id)->update(['updated_at'=>$now]);
                return DB::table(self::TABLE)->find($fileId);
            });
        }catch(\Throwable $e){
            if($path){try{$disk->delete($path);}catch(\Throwable $cleanup){report($cleanup);}}
            throw $e;
        }
        return response()->json(['id'=>(int)$record->id,'name'=>$record->name,'bytes'=>(int)$record->bytes],201)->header('Cache-Control','private, no-store');
    }
    private function download($row){
        abort_unless($row,404);
        $disk=Storage::disk('private_uploads');
        abort_unless($disk->exists($row->path),404);
        // Always download as inert bytes; never serve untrusted uploads inline.
        return $disk->download($row->path,'nexora-archivo-'.$row->id.'.'.(self::TYPES[$row->mime]??'bin'),[
            'Content-Type'=>'application/octet-stream','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff',
        ]);
    }
    public function customerFile(Request $request,int $id){
        abort_unless(self::available(),404);
        $owner=app(CustomerInboxController::class)->customer($request);
        return $this->download(DB::table(self::TABLE)->where('customer_id',$owner->id)->find($id));
    }
    public function adminFile(int $id){
        abort_unless(self::available(),404);
        return $this->download(DB::table(self::TABLE)->find($id));
    }
}
