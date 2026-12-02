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
            '2026_12_02_000001_add_nexora_media_trash_columns.php',
        ] as $file) (require database_path('migrations/'.$file))->up();
        Schema::dropIfExists('auditoria');
        Schema::create('auditoria', function (\\Illuminate\\Database\\Schema\\Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('usuario_id')->nullable();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('aplicacion_id')->nullable();
            $table->string('accion',100)->index();
            $table->string('entidad_tipo',120)->nullable();
            $table->unsignedBigInteger('entidad_id')->nullable();
            $table->text('descripcion')->nullable();
            $table->json('datos')->nullable();
            $table->string('ip',45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
        });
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

    public function test_media_activity_is_recorded_and_only_available_to_superadmins(): void
    {
        $id=$this->media();
        $this->loginAs('administrador');
        $this->getJson('/api/v1/sensaciones/studio/activity')->assertForbidden();

        $this->loginAs();
        $this->patchJson('/api/v1/sensaciones/studio/media/'.$id.'/metadata',[
            'title'=>'Contenido actualizado',
            'description'=>'Descripción revisada',
        ])->assertOk();
        $this->patchJson('/api/v1/sensaciones/studio/media/'.$id,['published'=>true])->assertOk();
        $this->deleteMedia($id)->assertOk();
        $this->postJson('/api/v1/sensaciones/studio/trash/'.$id.'/restore')->assertOk();

        foreach([
            'nexora_media_updated',
            'nexora_media_published',
            'nexora_media_trashed',
            'nexora_media_restored',
        ] as $action){
            $this->assertDatabaseHas('auditoria',['accion'=>$action,'usuario_id'=>9]);
        }

        $this->getJson('/api/v1/sensaciones/studio/activity')
            ->assertOk()
            ->assertJsonFragment(['action'=>'nexora_media_restored','actor_id'=>9,'actor_name'=>'Usuario #9'])
            ->assertJsonFragment(['action'=>'nexora_media_updated'])
            ->assertJsonFragment(['action'=>'nexora_media_published'])
            ->assertJsonFragment(['action'=>'nexora_media_trashed']);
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

    public function test_valid_password_moves_media_to_trash_without_deleting_files_or_references(): void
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
        $this->assertDatabaseHas('sensaciones_media',['id'=>$id,'deleted_by'=>9]);
        $this->assertNotNull(DB::table('sensaciones_media')->find($id)->deleted_at);
        $this->assertDatabaseHas('sensaciones_uploads',['media_id'=>$id]);
        $this->assertDatabaseHas('sensaciones_import_items',['kind'=>'media','target_id'=>$id]);
        Storage::disk('private_uploads')->assertExists('sensaciones/media/clip.mp4');
        Storage::disk('private_uploads')->assertExists('sensaciones/posters/clip.jpg');
        $this->getJson('/api/v1/sensaciones/media')->assertJsonMissingPath('data.0.id');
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
    public function test_trash_lists_expiry_and_restore_returns_media_to_the_library(): void
    {
        $id=$this->media();
        $this->loginAs();
        $this->deleteMedia($id)->assertOk();
        $this->getJson('/api/v1/sensaciones/studio/trash')
            ->assertOk()
            ->assertJsonPath('data.0.id',$id)
            ->assertJsonStructure(['data'=>[['deleted_at','expires_at','deleted_by','deleted_by_name']]]);
        $this->postJson('/api/v1/sensaciones/studio/trash/'.$id.'/restore')
            ->assertOk()
            ->assertJsonPath('id',$id);
        $this->assertDatabaseHas('sensaciones_media',['id'=>$id,'deleted_at'=>null,'deleted_by'=>null]);
        Storage::disk('private_uploads')->assertExists('sensaciones/media/clip.mp4');
    }

    public function test_empty_trash_requires_the_current_password_and_permanently_deletes_files(): void
    {
        $id=$this->media();
        $this->loginAs();
        $this->deleteMedia($id)->assertOk();
        $this->deleteJson('/api/v1/sensaciones/studio/trash',['current_password'=>'incorrecta'])
            ->assertUnprocessable()->assertJsonValidationErrors('current_password');
        $this->assertDatabaseHas('sensaciones_media',['id'=>$id]);
        $this->deleteJson('/api/v1/sensaciones/studio/trash',['current_password'=>'Correct-Account-Password-42'])
            ->assertOk()->assertJsonPath('deleted_count',1)->assertJsonPath('failed_count',0);
        $this->assertDatabaseMissing('sensaciones_media',['id'=>$id]);
        Storage::disk('private_uploads')->assertMissing('sensaciones/media/clip.mp4');
        Storage::disk('private_uploads')->assertMissing('sensaciones/posters/clip.jpg');
    }

    public function test_restore_is_refused_after_the_seven_day_retention_window(): void
    {
        $id=$this->media();
        DB::table('sensaciones_media')->where('id',$id)->update(['deleted_at'=>now()->subDays(8),'deleted_by'=>9]);
        $this->loginAs();
        $this->postJson('/api/v1/sensaciones/studio/trash/'.$id.'/restore')
            ->assertStatus(410);
        $this->assertDatabaseHas('sensaciones_media',['id'=>$id,'deleted_by'=>9]);
        Storage::disk('private_uploads')->assertExists('sensaciones/media/clip.mp4');
    }

    public function test_expired_trash_items_are_purged_but_recent_items_are_retained(): void
    {
        $expired=$this->media('video','sensaciones/media/expired.mp4','sensaciones/posters/expired.jpg');
        $recent=$this->media('photo','sensaciones/media/recent.jpg',null);
        DB::table('sensaciones_media')->where('id',$expired)->update(['deleted_at'=>now()->subDays(8),'deleted_by'=>9]);
        DB::table('sensaciones_media')->where('id',$recent)->update(['deleted_at'=>now()->subDays(2),'deleted_by'=>9]);

        $result=app(\App\Services\Sensaciones\MediaTrashService::class)->purgeExpired();
        $this->assertSame(1,$result['deleted_count']);
        $this->assertSame(0,$result['failed_count']);
        $this->assertDatabaseMissing('sensaciones_media',['id'=>$expired]);
        $this->assertDatabaseHas('sensaciones_media',['id'=>$recent]);
        Storage::disk('private_uploads')->assertMissing('sensaciones/media/expired.mp4');
        Storage::disk('private_uploads')->assertExists('sensaciones/media/recent.jpg');
    }

}
