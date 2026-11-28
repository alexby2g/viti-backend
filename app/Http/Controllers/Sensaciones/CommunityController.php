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
        return response()->json(DB::table(self::TABLE)->where('status','approved')
            ->select('id','author','title','kind','description','reviewed_at')
            ->orderByDesc('reviewed_at')->orderByDesc('id')->paginate(12));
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
        return response()->json($query->orderByDesc('id')->paginate(20));
    }

    public function review(Request $request, int $id) {
        $this->enabled();
        $data=$request->validate([
            'status'=>'required|in:approved,rejected',
            'expected_status'=>'required|in:pending,approved,rejected',
        ]);
        abort_unless(DB::table(self::TABLE)->where('id',$id)->exists(),404);
        $updated=DB::table(self::TABLE)->where('id',$id)->where('status',$data['expected_status'])
            ->update(['status'=>$data['status'],'reviewed_by'=>$request->user()->getAuthIdentifier(),
                'reviewed_at'=>now(),'updated_at'=>now()]);
        abort_unless($updated,409,'La propuesta cambió. Actualiza la lista antes de revisarla.');
        return response()->json(['id'=>$id,'status'=>$data['status']]);
    }
}
