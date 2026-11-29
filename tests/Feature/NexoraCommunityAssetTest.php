<?php
namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class NexoraCommunityAssetTest extends TestCase
{
    protected function setUp(): void {
        parent::setUp();
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite',config('database.default'));
        $this->assertSame(':memory:',config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
        (require database_path('migrations/2026_11_28_230000_create_nexora_community_proposals.php'))->up();
        (require database_path('migrations/2026_11_29_000000_create_nexora_community_assets.php'))->up();
        config(['sensaciones.enabled'=>true,'sensaciones.community_enabled'=>true,'sensaciones.community_assets_enabled'=>true]);
    }
    private function seedAsset(string $status,bool $visible): int {
        $id=DB::table('nexora_community_proposals')->insertGetId(['author'=>'Autor QA','title'=>'Trabajo QA','kind'=>'photo',
            'description'=>'Autorizado','contact_email'=>'qa@example.com','status'=>$status,
            'consented_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
        return DB::table('nexora_community_assets')->insertGetId(['proposal_id'=>$id,'kind'=>'photo',
            'mime'=>'image/jpeg','path'=>'nexora/community/qa.jpg','visible'=>$visible,'authorized_by'=>1,
            'authorized_at'=>now(),'created_at'=>now(),'updated_at'=>now()]);
    }
    public function test_pending_proposal_never_exposes_attachment(): void {
        $id=$this->seedAsset('pending',true);
        $this->getJson('/api/v1/sensaciones/community')->assertJsonCount(0,'data');
        $this->get('/api/v1/sensaciones/community/assets/'.$id.'/file')->assertNotFound();
    }
    public function test_approved_text_does_not_automatically_publish_attachment(): void {
        $id=$this->seedAsset('approved',false);
        $this->getJson('/api/v1/sensaciones/community')->assertJsonPath('data.0.asset',null);
        $this->get('/api/v1/sensaciones/community/assets/'.$id.'/file')->assertNotFound();
        DB::table('nexora_community_assets')->where('id',$id)->update(['visible'=>true]);
        $this->getJson('/api/v1/sensaciones/community')->assertJsonPath('data.0.asset.id',$id)
            ->assertJsonMissingPath('data.0.asset.path')->assertJsonMissingPath('data.0.contact_email');
    }
    public function test_asset_routes_require_auth_and_feature_flag(): void {
        $id=$this->seedAsset('approved',true);
        $this->postJson('/api/v1/sensaciones/studio/community/1/asset',[])->assertUnauthorized();
        $this->patchJson('/api/v1/sensaciones/studio/community/assets/'.$id,['visible'=>true])->assertUnauthorized();
        config(['sensaciones.community_assets_enabled'=>false]);
        $this->get('/api/v1/sensaciones/community/assets/'.$id.'/file')->assertNotFound();
        $this->getJson('/api/v1/sensaciones/community')->assertJsonPath('assets_enabled',false)->assertJsonMissingPath('data.0.asset');
    }
}
