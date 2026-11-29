<?php

namespace App\Http\Controllers\Sensaciones;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CommunityController extends Controller
{
    private const TABLE = 'nexora_community_proposals';

    private function enabled(): void {
        abort_unless(config('sensaciones.enabled') && config('sensaciones.community_enabled') && Schema::hasTable(self::TABLE), 404);
    }

    public function index() {
        $this->enabled();
        $page=DB::table(self::TABLE)->where('status','approved')
            ->select('id','author','title','kind','description','reviewed_at')
            ->orderByDesc('reviewed_at')->orderByDesc('id')->paginate(12);
        return response()->json($this->withAssets($page,false));
    }

    private function withAssets($page,bool $admin): array {
        $enabled=CommunityAssetController::available();
        if($enabled){
            $query=DB::table('nexora_community_assets')->whereIn('proposal_id',$page->getCollection()->pluck('id'));
            if(!$admin)$query->where('visible',true);
            $assets=$query->get()->keyBy('proposal_id');
            $page->through(function($row)use($assets){
                $row->asset=CommunityAssetController::present($assets->get($row->id));
                return $row;
            });
        }
        $uploads=$admin&&CreatorUploadController::available();
        if($uploads){
            $staged=CreatorUploadController::forProposals($page->getCollection()->pluck('id'));
            $page->through(function($row)use($staged){$row->creator_upload=CreatorUploadController::present($staged->get($row->id));return $row;});
        }
        $data=$page->toArray();
        if($admin)$data['creator_uploads_enabled']=$uploads;
        $data['assets_enabled']=$enabled;
        return $data;
    }

    public function submit(Request $request) {
        $this->enabled();
        $data=$request->validate([
            'author'=>'required|string|max:80',
            'title'=>'required|string|max:120',
            'kind'=>'required|in:photo,video,design',
            'description'=>'required|string|max:600',
            'contact_email'=>'required|email:rfc|max:254',
            'rights'=>'accepted',
            'review'=>'accepted',
            'consent'=>'accepted',
        ]);
        $now=now();
        DB::table(self::TABLE)->insert([
            'author'=>trim($data['author']),'title'=>trim($data['title']),
            'kind'=>$data['kind'],'description'=>trim($data['description']),
            'contact_email'=>$data['contact_email'],'status'=>'pending',
            'consented_at'=>$now,'created_at'=>$now,'updated_at'=>$now,
        ]);
        return response()->json(['status'=>'pending'],201);
    }

    public function studio(Request $request) {
        $this->enabled();
        $data=$request->validate(['status'=>'nullable|in:pending,approved,rejected']);
        $query=DB::table(self::TABLE);
        if(!empty($data['status']))$query->where('status',$data['status']);
        return response()->json($this->withAssets($query->orderByDesc('id')->paginate(20),true))->header('Cache-Control','private, no-store');
    }

    public function review(Request $request, int $id) {
        $this->enabled();
        $data=$request->validate([
            'status'=>'required|in:approved,rejected',
            'expected_status'=>'required|in:pending,approved,rejected',
        ]);
        abort_unless(DB::table(self::TABLE)->where('id',$id)->exists(),404);
        $updated=DB::transaction(function()use($request,$id,$data){
            $changed=DB::table(self::TABLE)->where('id',$id)->where('status',$data['expected_status'])
                ->update(['status'=>$data['status'],'reviewed_by'=>$request->user()->getAuthIdentifier(),
                    'reviewed_at'=>now(),'updated_at'=>now()]);
            if($changed&&$data['status']==='rejected'&&Schema::hasTable('nexora_community_assets')){
                DB::table('nexora_community_assets')->where('proposal_id',$id)->update(['visible'=>false,'updated_at'=>now()]);
            }
            return $changed;
        });
        abort_unless($updated,409,'La propuesta cambió. Actualiza la lista antes de revisarla.');
        return response()->json(['id'=>$id,'status'=>$data['status']]);
    }
}
