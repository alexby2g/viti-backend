<?php

namespace Tests\Feature;

use App\Models\Usuario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class NexoraMediaDeletionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('sqlite',config('database.default'));
        $this->assertSame(':memory:',config('database.connections.sqlite.database'));
        $this->assertEmpty(config('database.connections.sqlite.url'));
        DB::beginTransaction();
        foreach([
            '2026_11_27_230000_create_sensaciones_media_table.php',
            '2026_11_27_230001_create_sensaciones_collections.php',
            '2026_11_27_230002_create_sensaciones_settings.php',
            '2026_11_27_230003_create_sensaciones_import_items.php',
            '2026_11_28_000000_add_sensaciones_video_posters.php',
        ] as $file) (require database_path('migrations/'.$file))->up();
        config(['sensaciones.enabled'=>true]);
        Storage::fake('private_uploads');
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    protected function tearDown(): void
    {
        if(DB::transactionLevel()>0) DB::rollBack();
        parent::tearDown();
    }

    private function loginAs(string $role='superadmin'): void
    {
        $user=new Usuario();
        $user->forceFill([
            'id'=>9,
            'rol'=>$role,
            'password'=>Hash::make('Correct-Account-Password-42'),
        ]);
        Sanctum::actingAs($user);
    }

    private function media(string $kind='video',string $path='sensaciones/media/clip.mp4',?string $poster='sensaciones/posters/clip.jpg'): int
    {
        Storage::disk('private_uploads')->put($path,'original-media-bytes');
        if($poster) Storage::disk('private_uploads')->put($poster,'poster-bytes');
        return DB::table('sensaciones_media')->insertGetId([
            'usuario_id'=>9,
            'title'=>'Contenido de prueba',
            'description'=>'Material de prueba',
            'kind'=>$kind,
            'path'=>$path,
            'mime'=>$kind==='video'?'video/mp4':'image/jpeg',
            'poster_path'=>$poster,
            'poster_mime'=>$poster?'image/jpeg':null,
            'published'=>false,
            'created_at'=>now(),
            'updated_at'=>now(),
        ]);
    }

    private function deleteMedia(int $id,array $payload=['current_password'=>'Correct-Account-Password-42'])
    {
        return $this->deleteJson('/api/v1/sensaciones/studio/media/'.$id,$payload);
    }

    public function test_delete_requires_authenticated_superadmin_and_current_password(): void
    {
        $id=$this->media();
        $this->deleteMedia($id)->assertUnauthorized();
        $this->loginAs('administrador');
        $this->deleteMedia($id)->assertForbidden();
        $this->loginAs();
        $this->deleteMedia($id,[])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->deleteMedia($id,['current_password'=>'incorrecta'])->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertDatabaseHas('sensaciones_media',['id'=>$id]);
        Storage::disk('private_uploads')->assertExists('sensaciones/media/clip.mp4');
    }

    public function test_valid_password_deletes_media_poster_and_stale_upload_references(): void
    {
        $id=$this->media();
        DB::table('sensaciones_uploads')->insert([
            'id'=>'8aaf3e2d-8b8a-4a8b-aabc-8b1f91dd0101',
            'usuario_id'=>9,
            'title'=>'Contenido de prueba',
            'mime'=>'video/mp4',
            'bytes'=>18,
            'expires_at'=>now()->addHour(),
            'media_id'=>$id,
            'created_at'=>now(),
            'updated_at'=>now(),
        ]);
        DB::table('sensaciones_import_items')->insert([
            'source'=>'qa',
            'source_key'=>'video-1',
            'fingerprint'=>str_repeat('a',64),
            'kind'=>'media',
            'target_id'=>$id,
            'created_at'=>now(),
            'updated_at'=>now(),
        ]);
        $this->loginAs();
        $this->deleteMedia($id)->assertOk()->assertJsonPath('id',$id);
        $this->assertDatabaseMissing('sensaciones_media',['id'=>$id]);
        $this->assertDatabaseMissing('sensaciones_uploads',['media_id'=>$id]);
        $this->assertDatabaseMissing('sensaciones_import_items',['kind'=>'media','target_id'=>$id]);
        Storage::disk('private_uploads')->assertMissing('sensaciones/media/clip.mp4');
        Storage::disk('private_uploads')->assertMissing('sensaciones/posters/clip.jpg');
    }

    public function test_delete_is_blocked_when_media_is_used_by_brand_settings(): void
    {
        $id=$this->media('video');
        DB::table('sensaciones_settings')->insert([
            'id'=>1,
            'settings'=>json_encode(['intro_id'=>$id]),
            'created_at'=>now(),
            'updated_at'=>now(),
        ]);
        $this->loginAs();
        $this->deleteMedia($id)->assertStatus(409)->assertJsonPath('message','Este contenido está utilizado como logotipo o video de presentación. Cámbialo primero en Identidad visual.');
        $this->assertDatabaseHas('sensaciones_media',['id'=>$id]);
        Storage::disk('private_uploads')->assertExists('sensaciones/media/clip.mp4');
    }

    public function test_delete_is_blocked_when_media_is_used_by_an_album_or_project(): void
    {
        $id=$this->media('photo','sensaciones/media/photo.jpg',null);
        DB::table('sensaciones_collections')->insert([
            'kind'=>'album',
            'title'=>'Álbum protegido',
            'description'=>null,
            'media_ids'=>json_encode([$id]),
            'cover_id'=>$id,
            'published'=>false,
            'created_at'=>now(),
            'updated_at'=>now(),
        ]);
        $this->loginAs();
        $this->deleteMedia($id)->assertStatus(409);
        $this->assertDatabaseHas('sensaciones_media',['id'=>$id]);
        Storage::disk('private_uploads')->assertExists('sensaciones/media/photo.jpg');
    }

    public function test_delete_refuses_unmanaged_storage_paths(): void
    {
        $id=$this->media('video','other/private.mp4',null);
        $this->loginAs();
        $this->deleteMedia($id)->assertStatus(409);
        $this->assertDatabaseHas('sensaciones_media',['id'=>$id]);
        Storage::disk('private_uploads')->assertExists('other/private.mp4');
    }
}
