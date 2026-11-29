<?php
namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CustomerQuoteController extends Controller
{
    private const Q='nexora_customer_quotes';
    private const T='nexora_customer_threads';
    private const C='nexora_customers';

    public static function available(): bool {
        return config('sensaciones.enabled') && config('sensaciones.customer_inbox_enabled')
            && config('sensaciones.customer_quotes_enabled') && Schema::hasTable(self::Q)
            && Schema::hasTable(self::T) && Schema::hasTable(self::C);
    }
    private function enabled(): void { abort_unless(self::available(),404); }
    private function json(array $data,int $status=200) {
        return response()->json($data,$status)->header('Cache-Control','private, no-store');
    }
    private function listing(int $thread): array {
        return DB::table(self::Q)->where('thread_id',$thread)
            ->select('id','thread_id','title','scope','amount_centavos','status','decided_at','created_at')
            ->orderByDesc('id')->paginate(20)->toArray();
    }
    public function customerIndex(Request $request,int $id,CustomerInboxController $inbox) {
        $this->enabled();$customer=$inbox->customer($request);
        abort_unless(DB::table(self::T)->where('customer_id',$customer->id)->where('id',$id)->exists(),404);
        abort_unless($customer->status==='approved',403);
        return $this->json(['currency'=>'BOB','quotes'=>$this->listing($id)]);
    }
    public function studioIndex(int $id) {
        $this->enabled();abort_unless(DB::table(self::T)->where('id',$id)->exists(),404);
        return $this->json(['currency'=>'BOB','quotes'=>$this->listing($id)]);
    }
    public function issue(Request $request,int $id) {
        $this->enabled();
        $d=$request->validate(['title'=>'required|string|max:120','scope'=>'required|string|max:4000',
            'amount_centavos'=>'required|integer|min:1|max:100000000']);
        $quote=DB::transaction(function()use($request,$id,$d){
            $ownerId=DB::table(self::T)->where('id',$id)->value('customer_id');
            abort_unless($ownerId,404);
            $owner=DB::table(self::C)->where('id',$ownerId)->lockForUpdate()->first();
            abort_unless($owner&&$owner->status==='approved',409,'El cliente debe estar aprobado.');
            $thread=DB::table(self::T)->where('id',$id)->where('customer_id',$ownerId)->lockForUpdate()->first();
            abort_unless($thread&&$thread->status==='open',409,'La solicitud debe estar abierta.');
            abort_if(DB::table(self::Q)->where('thread_id',$id)->whereIn('status',['issued','accepted'])->exists(),409,'Ya existe una cotización vigente o aceptada.');
            abort_if(DB::table(self::Q)->where('thread_id',$id)->count()>=30,409,'Límite de cotizaciones.');
            return DB::table(self::Q)->insertGetId(['thread_id'=>$id,'title'=>trim($d['title']),
                'scope'=>trim($d['scope']),'amount_centavos'=>(int)$d['amount_centavos'],'status'=>'issued',
                'issued_by'=>$request->user()->getAuthIdentifier(),'created_at'=>now(),'updated_at'=>now()]);
        });
        return $this->json(['id'=>$quote,'status'=>'issued','currency'=>'BOB'],201);
    }
    public function decide(Request $request,int $id,int $quote,CustomerInboxController $inbox) {
        $this->enabled();$inbox->customer($request);
        $d=$request->validate(['status'=>'required|in:accepted,rejected']);
        DB::transaction(function()use($request,$id,$quote,$inbox,$d){
            $owner=$inbox->customer($request,true);
            $thread=DB::table(self::T)->where('id',$id)->where('customer_id',$owner->id)->lockForUpdate()->first();
            abort_unless($thread,404);abort_unless($owner->status==='approved',403);
            abort_unless($thread->status==='open',409);
            $row=DB::table(self::Q)->where('thread_id',$id)->where('id',$quote)->lockForUpdate()->first();
            abort_unless($row,404);abort_unless($row->status==='issued',409,'La cotización ya fue procesada.');
            DB::table(self::Q)->where('id',$quote)->update(['status'=>$d['status'],'decided_at'=>now(),'updated_at'=>now()]);
        });
        return $this->json(['status'=>$d['status']]);
    }
    public function withdraw(int $id,int $quote) {
        $this->enabled();
        DB::transaction(function()use($id,$quote){
            $thread=DB::table(self::T)->where('id',$id)->lockForUpdate()->first();
            abort_unless($thread,404);
            $row=DB::table(self::Q)->where('thread_id',$id)->where('id',$quote)->lockForUpdate()->first();
            abort_unless($row,404);abort_unless($row->status==='issued',409,'Solo se pueden retirar cotizaciones pendientes.');
            DB::table(self::Q)->where('id',$quote)->update(['status'=>'withdrawn','decided_at'=>now(),'updated_at'=>now()]);
        });
        return $this->json(['status'=>'withdrawn']);
    }
}
