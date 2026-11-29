<?php
namespace Tests\Feature;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class NexoraCreatorUploadTest extends TestCase
{
    protected function setUp(): void {
        parent::setUp();
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite',config('database.default'));
        $this->assertSame(':memory:',config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
        foreach([
            '2026_11_28_230000_create_nexora_community_proposals.php',
            '2026_11_29_000000_create_nexora_community_assets.php',
            '2026_11_29_010000_create_nexora_creator_profiles.php',
            '2026_11_29_020000_create_nexora_creator_access.php',
            '2026_11_29_030000_create_nexora_creator_uploads.php',
        ] as $file) (require database_path('migrations/'.$file))->up();
        config(['sensaciones.enabled'=>true,'sensaciones.community_enabled'=>true,
            'sensaciones.community_assets_enabled'=>true,'sensaciones.creator_profiles_enabled'=>true,
            'sensaciones.creator_access_enabled'=>true,'sensaciones.creator_uploads_enabled'=>true]);
        // Exercise authorization independently of the shared per-IP rate limit.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Storage::fake('private_uploads');
    }

    private function creator(string $name,string $token): int {
        $now=now();
        $p=DB::table('nexora_community_proposals')->insertGetId([
            'author'=>$name,'title'=>'Inicial','kind'=>'photo','description'=>'Trabajo',
            'contact_email'=>strtolower($name).'@example.com','status'=>'approved',
            'consented_at'=>$now,'created_at'=>$now,'updated_at'=>$now,
        ]);
        $id=DB::table('nexora_creator_profiles')->insertGetId([
            'anchor_proposal_id'=>$p,'name'=>$name,'specialty'=>'photo','published'=>false,
            'authorized_by'=>1,'authorized_at'=>$now,'created_at'=>$now,'updated_at'=>$now,
        ]);
        DB::table('nexora_creator_access')->insert([
            'profile_id'=>$id,'session_hash'=>hash('sha256',$token),'session_expires_at'=>now()->addHour(),
            'granted_by'=>1,'created_at'=>$now,'updated_at'=>$now,
        ]);
        return $id;
    }

    private function proposal(string $token): int {
        return $this->postJson('/api/v1/sensaciones/creator-access/proposals',[
            'title'=>'Foto QA','kind'=>'photo','description'=>'Material autorizado',
            'rights'=>true,'review'=>true,'consent'=>true,
        ],['X-Nexora-Creator-Token'=>$token])->assertCreated()->json('id');
    }

    private function image(): UploadedFile {
        // A real 1x1 PNG fixture, independent of GD.
        $png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jR1sAAAAASUVORK5CYII=');
        return UploadedFile::fake()->createWithContent('qa.png',$png);
    }

    public function test_upload_is_scoped_private_and_cannot_be_duplicated(): void {
        $a=str_repeat('a',64);$b=str_repeat('b',64);
        $this->creator('AutorA',$a);$this->creator('AutorB',$b);
        $id=$this->proposal($a);$path='/api/v1/sensaciones/creator-access/proposals/'.$id.'/upload';
        $this->post($path,['file'=>$this->image(),'rights'=>'1'],['Accept'=>'application/json','X-Nexora-Creator-Token'=>$b])->assertNotFound();
        $this->post($path,['file'=>$this->image(),'rights'=>'1'],['Accept'=>'application/json'])->assertUnauthorized();
        $result=$this->post($path,['file'=>$this->image(),'rights'=>'1'],['Accept'=>'application/json','X-Nexora-Creator-Token'=>$a])
            ->assertCreated()->assertJsonPath('status','pending')->assertJsonMissingPath('path');
        $upload=$result->json('id');
        $row=DB::table('nexora_creator_uploads')->find($upload);
        Storage::disk('private_uploads')->assertExists($row->path);
        $this->assertDatabaseCount('nexora_community_assets',0);
        $this->getJson('/api/v1/sensaciones/creator-access/dashboard',['X-Nexora-Creator-Token'=>$a])
            ->assertJsonPath('proposals.data.0.upload.status','pending')->assertJsonPath('proposals.data.0.can_upload',false)
            ->assertJsonMissingPath('proposals.data.0.upload.path');
        $this->getJson('/api/v1/sensaciones/creator-access/dashboard',['X-Nexora-Creator-Token'=>$b])
            ->assertJsonCount(0,'proposals.data');
        $this->getJson('/api/v1/sensaciones/studio/community/creator-uploads/'.$upload.'/file')->assertUnauthorized();
        $this->patchJson('/api/v1/sensaciones/studio/community/creator-uploads/'.$upload,['status'=>'accepted','rights'=>true])->assertUnauthorized();
        $this->post($path,['file'=>$this->image(),'rights'=>'1'],['Accept'=>'application/json','X-Nexora-Creator-Token'=>$a])->assertStatus(409);
    }

    public function test_disabled_feature_and_missing_consent_prevent_upload(): void {
        $token=str_repeat('c',64);$this->creator('AutorC',$token);$id=$this->proposal($token);
        $path='/api/v1/sensaciones/creator-access/proposals/'.$id.'/upload';
        $headers=['Accept'=>'application/json','X-Nexora-Creator-Token'=>$token];
        $this->post($path,['file'=>$this->image()],$headers)->assertUnprocessable();
        config(['sensaciones.creator_uploads_enabled'=>false]);
        $this->post($path,['file'=>$this->image(),'rights'=>'1'],$headers)->assertNotFound();
        $this->assertDatabaseCount('nexora_creator_uploads',0);
    }
}
