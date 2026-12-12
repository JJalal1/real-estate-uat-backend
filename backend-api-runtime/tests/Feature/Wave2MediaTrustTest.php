<?php
namespace Tests\Feature;

use App\Models\Property;
use App\Models\PropertyAsset;
use App\Models\Role;
use App\Models\User;
use App\Models\ListingReview;
use App\Services\ListingImageService;
use App\Services\ListingWatermarkService;
use App\Services\PropertyIdentityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Wave2MediaTrustTest extends TestCase
{
    use RefreshDatabase;

    public function test_media_reviews_follow_claim_permissions_preserve_ads_and_are_idempotent(): void
    {
        [$owner,$oh]=$this->user('w2-image-owner@example.test','+967731200001');
        [$agent,$ah]=$this->user('w2-image-agent@example.test','+967731200002',['support_agent']);
        [, $bh]=$this->user('w2-image-agent-b@example.test','+967731200003',['support_agent']);
        $ad=$this->publishedListing($owner,'Image review');
        $ad->forceFill(['status'=>'draft','review_status'=>'submitted','review_assigned_to_user_id'=>null])->save();
        // This test isolates media decisions. Complete the independent identity
        // check so approval reaches the media gate in the current review flow.
        app(PropertyIdentityService::class)->evaluate($ad->fresh(), $owner);
        $this->assertNotNull($ad->fresh()->duplicate_checked_at);
        $image=$ad->images()->create(['path'=>'listing-originals/test/source.jpg','sort_order'=>0,'is_primary'=>true]);
        $url="/api/admin/listing-review/listings/$ad->id/media-review";
        $payload=['image_id'=>$image->id,'image_token'=>hash('sha256',$image->path.'|'),'decision'=>'uncertain','reason'=>'أرض فارغة تحتاج توضيحًا من المعلن.'];
        $this->withHeaders($oh)->postJson($url,$payload)->assertForbidden();
        $this->withHeaders($ah)->postJson($url,$payload)->assertConflict();
        $this->withHeaders($ah)->postJson("/api/admin/listing-review/listings/$ad->id/start")->assertOk();
        $this->withHeaders($bh)->postJson($url,$payload)->assertConflict();
        $one=$this->withHeaders($ah)->postJson($url,$payload)->assertOk()->assertJsonPath('data.checker','human_review');
        $this->withHeaders($ah)->postJson($url,$payload)->assertOk()->assertJsonPath('data.review_id',$one->json('data.review_id'));
        $this->assertSame(1,ListingReview::where('action','media_relevance_review')->count());
        $this->assertSame('under_review',$ad->fresh()->review_status);
        $this->assertDatabaseHas('property_images',['id'=>$image->id,'path'=>$image->path]);
        $this->withHeaders($ah)->getJson("/api/admin/listing-review/listings/$ad->id")->assertOk()->assertJsonPath('data.images.0.relevance_review.decision','uncertain');
        $payload['decision']='unrelated';$payload['reason']='الصورة لمنتج غير مرتبط بالعقار المعروض.';
        $this->withHeaders($ah)->postJson($url,$payload)->assertOk();
        $this->withHeaders($ah)->postJson("/api/admin/listing-review/listings/$ad->id/approve",[])
            ->assertConflict()
            ->assertJsonPath('message','لا يمكن اعتماد الإعلان قبل استبدال أو معالجة الصور المصنفة غير مرتبطة بالعقار.');
        $this->assertSame('under_review',$ad->fresh()->review_status);
        $this->assertDatabaseCount('property_images',1);
        $this->assertDatabaseHas('audit_logs',['action'=>'listing.media_relevance_reviewed','actor_user_id'=>$agent->id]);
        // A replaced image may never inherit the old file's assessment.
        $image->update(['path'=>'listing-originals/test/replaced.jpg']);
        $this->withHeaders($ah)->postJson($url,$payload)->assertConflict();
        $this->withHeaders($ah)->getJson("/api/admin/listing-review/listings/$ad->id")->assertOk()->assertJsonPath('data.images.0.relevance_review.decision','pending');
        $otherListing = $this->publishedListing($owner, 'Other listing');
        $otherListing->forceFill(['status' => 'draft', 'review_status' => 'draft'])->save();
        $other=$otherListing->images()->create(['path'=>'listing-originals/other.jpg']);
        $payload['image_id']=$other->id;
        $this->withHeaders($ah)->postJson($url,$payload)->assertNotFound();
        // The approved listing decision covers photos without an explicit rejection.
        $this->withHeaders($ah)->postJson("/api/admin/listing-review/listings/$ad->id/approve", [])
            ->assertOk()->assertJsonPath('data.review_status', 'approved');
    }

    public function test_publication_requires_safety_approval_for_the_current_file_and_revision_when_enabled(): void
    {
        config(['listing_media.safety_required' => true, 'listing_media.safety_revision' => 'synthetic-a']);
        [$owner, $ownerHeaders] = $this->user('image-safety@example.test', '+967731200051');
        [, $staff] = $this->user('image-safety-agent@example.test', '+967731200052', ['support_agent']);
        $listing = $this->publishedListing($owner, 'Synthetic photo safety');
        $listing->forceFill(['status' => 'pending', 'review_status' => 'submitted', 'published_at' => null])->save();
        app(PropertyIdentityService::class)->evaluate($listing->fresh(), $owner);
        $photo = $listing->images()->create(['path' => 'listing-originals/test/fixture-a.jpg']);
        $base = "/api/admin/listing-review/listings/{$listing->id}";
        $this->postJson("$base/start", [], $staff)->assertOk();
        $this->postJson("$base/approve", [], $staff)->assertConflict();
        $review = [
            'image_id' => $photo->id, 'image_token' => hash('sha256', $photo->path.'|'),
            'decision' => 'relevant', 'safety' => 'rejected', 'reason' => 'قرار اختبار اصطناعي',
        ];
        $this->postJson("$base/media-review", $review, $ownerHeaders)->assertForbidden();
        $this->postJson("$base/media-review", $review, $staff)->assertOk()->assertJsonPath('data.safety', 'rejected');
        $this->postJson("$base/approve", [], $staff)->assertConflict();
        $this->getJson("/api/properties/{$listing->id}")->assertNotFound();
        $review['safety'] = 'approved';
        $this->postJson("$base/media-review", $review, $staff)->assertOk();
        config(['listing_media.safety_revision' => 'synthetic-b']);
        $this->postJson("$base/approve", [], $staff)->assertConflict();
        $photo->update(['path' => 'listing-originals/test/fixture-b.jpg']);
        $this->postJson("$base/media-review", $review, $staff)->assertConflict();
        $review['image_token'] = hash('sha256', $photo->path.'|');
        $this->postJson("$base/media-review", $review, $staff)->assertOk()->assertJsonPath('data.safety', 'approved');
        $this->postJson("$base/approve", [], $staff)->assertOk()->assertJsonPath('data.review_status', 'approved');
    }

    public function test_video_requires_the_assigned_human_decision_before_listing_publication(): void
    {
        config(['listing_video.playback'=>true]);
        [$owner, $ownerHeaders] = $this->user('video-owner@example.test', '+967731200061');
        [, $staff] = $this->user('video-agent@example.test', '+967731200062', ['support_agent']);
        [, $other] = $this->user('video-other@example.test', '+967731200063', ['support_agent']);
        $listing = $this->publishedListing($owner, 'Synthetic video review');
        $listing->forceFill(['status'=>'draft', 'review_status'=>'submitted', 'published_at'=>null])->save();
        app(PropertyIdentityService::class)->evaluate($listing->fresh(), $owner);
        $listing->images()->create(['path'=>'listing-originals/test/fixture.jpg']);
        $draft = \App\Models\ListingEditorDraft::create([
            'user_id'=>$owner->id, 'client_key'=>(string) \Illuminate\Support\Str::uuid(),
            'property_id'=>$listing->id, 'revision'=>1, 'payload'=>[], 'images'=>[],
        ]);
        $video = \App\Models\ListingVideo::create([
            'actor_id'=>$owner->id, 'draft_id'=>$draft->id, 'property_id'=>$listing->id,
            'file_key'=>(string) \Illuminate\Support\Str::uuid(), 'bytes'=>16384,
            'declared_duration_ms'=>1000, 'duration_ms'=>1000, 'sha256'=>str_repeat('a', 64),
            'mime'=>'video/mp4', 'state'=>'ready', 'attempt'=>1, 'expires_at'=>now()->addDay(),
            'renditions'=>['economy'=>['bytes'=>2048]],
        ]);
        $base = "/api/admin/listing-review/listings/$listing->id";
        $this->postJson("$base/start", [], $staff)->assertOk();
        $this->postJson("$base/approve", [], $staff)->assertConflict()
            ->assertJsonPath('message', 'اعتماد الفيديو الحالي مطلوب قبل نشر الإعلان.');
        $decision = ['video_id'=>$video->id, 'decision'=>'rejected', 'reason'=>'المقطع الاصطناعي يحتاج تصحيحًا.'];
        $this->postJson("$base/video-review", $decision, $ownerHeaders)->assertForbidden();
        $this->postJson("$base/video-review", $decision, $other)->assertConflict();
        $this->postJson("$base/video-review", $decision, $staff)->assertOk()->assertJsonPath('data.review', 'rejected');
        $this->postJson("$base/approve", [], $staff)->assertConflict();
        $this->getJson("/api/properties/$listing->id")->assertNotFound();
        $decision['decision'] = 'approved';
        $this->postJson("$base/video-review", $decision, $staff)->assertOk()->assertJsonPath('data.review', 'approved');
        $this->postJson("$base/approve", [], $staff)->assertOk()->assertJsonPath('data.review_status', 'approved');
        $this->getJson("/api/properties/$listing->id")->assertOk()->assertJsonPath('data.video.id', $video->id);
    }

    public function test_comparison_photo_is_private_and_bound_to_the_reviewed_candidate(): void
    {
        Storage::fake('local');
        Storage::fake('public');
        [$owner, $ownerHeaders] = $this->user('w2-comparison-owner@example.test', '+967731200011');
        [, $reviewerHeaders] = $this->user('w2-comparison-reviewer@example.test', '+967731200012', ['support_agent']);
        [, $otherReviewerHeaders] = $this->user('w2-comparison-other@example.test', '+967731200013', ['support_agent']);
        $listing = $this->publishedListing($owner, 'Comparison listing');
        $listing->forceFill(['status' => 'draft', 'review_status' => 'submitted'])->save();
        $candidate = $this->publishedListing($owner, 'Nearby listing');
        $candidate->forceFill(['status' => 'draft', 'review_status' => 'submitted'])->save();
        $file = UploadedFile::fake()->createWithContent('camera.jpg', $this->jpegWithExif(1));
        $path = app(ListingImageService::class)->store($file, 'listing-originals/wave2');
        $image = $candidate->images()->create(['path' => $path, 'sort_order' => 0, 'is_primary' => true]);
        $reviewUrl = "/api/admin/listing-review/listings/{$listing->id}";
        $photoUrl = "$reviewUrl/duplicates/{$candidate->id}/images/{$image->id}";

        $this->withHeaders($reviewerHeaders)->postJson("$reviewUrl/start")->assertOk();
        $this->withHeaders($reviewerHeaders)->getJson($reviewUrl)->assertOk()
            ->assertJsonPath('data.likely_duplicate_candidates.0.image_url', $photoUrl)
            ->assertJsonPath('data.likely_duplicate_candidates.0.currency', 'YER');
        $this->withHeaders($ownerHeaders)->get($photoUrl)->assertForbidden();
        $this->withHeaders($otherReviewerHeaders)->get($photoUrl)->assertForbidden();
        $this->withHeaders($reviewerHeaders)->get($photoUrl)->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $candidate->forceFill(['review_status' => 'draft'])->save();
        $this->withHeaders($reviewerHeaders)->get($photoUrl)->assertNotFound();
    }

    public function test_similar_street_photos_and_dimensions_are_not_exact_house_identity(): void
    {
        [$a]=$this->user('w2-near-a@example.test','+967731200004');
        [$b]=$this->user('w2-near-b@example.test','+967731200005');
        $first=$this->publishedListing($a,'Similar A');
        $first->forceFill(['address'=>'صنعاء حدة جوار السوق','area_m2'=>220,'latitude'=>15.36,'longitude'=>44.19])->save();
        $second=$this->publishedListing($b,'Similar B');
        $second->forceFill(['status'=>'draft','review_status'=>'draft','address'=>'صنعاء حدة جوار السوق','area_m2'=>221,'latitude'=>15.36007,'longitude'=>44.19004])->save();
        $result=app(PropertyIdentityService::class)->evaluate($second,$b);
        $this->assertSame('possible_duplicate',$result['decision']);
        $this->assertNotContains('same_explicit_house_reference',$result['signals']);
        $this->assertSame('draft',$second->fresh()->status);
    }

    public function test_watermark_remains_off_without_approval_and_invalid_activation_fails_closed(): void
    {
        $service=app(ListingWatermarkService::class);
        $this->assertSame('v1',$service->version());
        config(['listing_media.watermark.enabled'=>true,'listing_media.watermark.approved_sha256'=>'']);
        $this->expectException(\RuntimeException::class);
        $service->version();
    }

    public function test_pinned_vector_pipeline_keeps_original_private_and_sanitizes_all_cached_variants(): void
    {
        Storage::fake('local');Storage::fake('public');
        $geometryPath=resource_path('brand/aqer-approved.json');
        $originalGeometry=is_file($geometryPath)?file_get_contents($geometryPath):null;
        $geometry=json_encode(['approval'=>'owner-approved','layers'=>[['polygons'=>[[[0.1,0.1],[0.9,0.1],[0.9,0.9],[0.1,0.9]]],'holes'=>[]]]]);
        file_put_contents($geometryPath,$geometry);
        try {
            config(['listing_media.watermark.enabled'=>true,'listing_media.watermark.approved_sha256'=>hash('sha256',$geometry)]);
            $bytes=$this->jpegWithExif(6);$service=app(ListingImageService::class);
            $path=$service->store(UploadedFile::fake()->createWithContent('camera.jpg',$bytes),'listing-originals/wave2');
            $this->assertSame($bytes,Storage::disk('local')->get($path));Storage::disk('public')->assertMissing($path);
            foreach(array_keys(config('listing_media.variants')) as $name) {
                $target=$service->variantPath($path,$name);$encoded=Storage::disk('local')->get($target);
                $this->assertStringContainsString('/v2-wm-',$target);
                $this->assertStringNotContainsString('Exif',$encoded);$this->assertStringNotContainsString('PRIVATE_CAMERA',$encoded);
                $info=getimagesizefromstring($encoded);$this->assertGreaterThan($info[0],$info[1]);
                $this->assertSame('image/jpeg',$info['mime']);
                $hash=hash('sha256',$encoded);
                // Cached delivery must work even when re-reading the private original would fail.
                Storage::disk('local')->delete($path);
                $service->response($path,$name,true);
                $this->assertSame($hash,hash('sha256',Storage::disk('local')->get($target)));
                Storage::disk('local')->put($path,$bytes);
            }
            $image=imagecreatefromstring(Storage::disk('local')->get($service->variantPath($path,'gallery')));
            $this->assertNotFalse($image);imagedestroy($image);
            $this->assertSame(0,DB::table('property_sai_terms')->count());
        } finally {
            if ($originalGeometry===null) unlink($geometryPath);
            else file_put_contents($geometryPath,$originalGeometry);
        }
    }

    public function test_shipped_owner_approved_identity_is_pinned_and_usable_only_on_explicit_activation(): void
    {
        $path=resource_path('brand/aqer-approved.json');
        $this->assertSame('owner-approved',json_decode(file_get_contents($path),true)['approval']);
        $this->assertSame(hash_file('sha256',$path),config('listing_media.watermark.approved_sha256'));
        $this->assertFalse(config('listing_media.watermark.enabled'));
        $this->assertSame('v1',app(ListingWatermarkService::class)->version());
        config(['listing_media.watermark.enabled'=>true]);
        $service=app(ListingWatermarkService::class);
        $this->assertSame('v2-wm-'.substr(hash_file('sha256',$path),0,20),$service->version());
        foreach([30,220] as $background) {
            $image=imagecreatetruecolor(640,480);
            imagefill($image,0,0,imagecolorallocate($image,$background,$background,$background));
            ob_start();imagepng($image);$before=ob_get_clean();
            $service->apply($image);
            ob_start();imagepng($image);$after=ob_get_clean();
            $this->assertNotSame(hash('sha256',$before),hash('sha256',$after));
            $this->assertSame([640,480],array_slice(getimagesizefromstring($after),0,2));
            imagedestroy($image);
        }
    }

    public function test_image_removal_cleans_both_derivative_versions_after_activation_and_rollback(): void
    {
        Storage::fake('local'); Storage::fake('public');
        [$owner] = $this->user('watermark-cleanup@example.test', '+967731200006');
        $listing = $this->publishedListing($owner, 'Synthetic cleanup');
        foreach ([false, true] as $enabledAtDelete) {
            $service = app(ListingImageService::class);
            config(['listing_media.watermark.enabled'=>false]);
            $path = $service->store(UploadedFile::fake()->image('synthetic.jpg', 640, 480), 'listing-originals/cleanup');
            $targets = [];
            foreach (array_keys(config('listing_media.variants')) as $variant) $targets[] = $service->variantPath($path, $variant);
            config(['listing_media.watermark.enabled'=>true]);
            foreach (array_keys(config('listing_media.variants')) as $variant) {
                $service->response($path, $variant, true);
                $targets[] = $service->variantPath($path, $variant);
            }
            $image = $listing->images()->create(['path'=>$path]);
            config(['listing_media.watermark.enabled'=>$enabledAtDelete]);
            $service->removeIfUnused($path);
            foreach ([$path, ...$targets] as $target) Storage::disk('local')->assertExists($target);
            $image->delete();
            $service->removeIfUnused($path);
            foreach ([$path, ...$targets] as $target) Storage::disk('local')->assertMissing($target);
        }
    }

    private function user(string $email,string $phone,array $roles=[]): array
    {
        $user=User::query()->create(['name'=>'Stage 11 User','email'=>$email,'phone'=>$phone,'phone_verified_at'=>now(),'account_status'=>User::STATUS_ACTIVE,'password'=>Hash::make('StrongPass123!')]);
        $sync=[];foreach(array_unique(array_merge(['registered_user'],$roles)) as $key){$role=Role::query()->where('key',$key)->firstOrFail();$sync[$role->id]=['assigned_by_user_id'=>null,'created_at'=>now()];}$user->roles()->sync($sync);
        $plain='re11_'.substr(hash('sha512',$email),0,78);$user->apiTokens()->create(['name'=>'stage11-test','token_hash'=>hash('sha256',$plain),'token_prefix'=>substr($plain,0,12),'expires_at'=>now()->addHour()]);
        return [$user,['Authorization'=>'Bearer '.$plain,'Accept'=>'application/json']];
    }

    private function publishedListing(User $advertiser,string $title): Property
    {
        $asset=PropertyAsset::query()->create(['created_by_user_id'=>$advertiser->id,'identity_hash'=>hash('sha256',$advertiser->email.'|'.$title),'identity_version'=>1,'property_type'=>'house','canonical_address'=>'Stage 11 Address','canonical_latitude'=>15.3694,'canonical_longitude'=>44.1910,'area_m2'=>220,'bedrooms'=>4,'bathrooms'=>3,'status'=>'active']);
        return Property::query()->create(['user_id'=>$advertiser->id,'property_asset_id'=>$asset->id,'owner_key'=>null,'title'=>$title,'description'=>'Stage 11 published listing','purpose'=>'sale','type'=>'house','price'=>55000000,'currency'=>'YER','area_m2'=>220,'bedrooms'=>4,'bathrooms'=>3,'address'=>'Stage 11 Address','latitude'=>15.3694,'longitude'=>44.1910,'status'=>'published','review_status'=>'approved','published_at'=>now(),'contact_phone'=>'+967700000000','contact_whatsapp'=>'+967700000000']);
    }
    private function jpegWithExif(int $orientation): string
    {
        $image=imagecreatetruecolor(800,400);
        foreach ([[0,0,399,199,255,0,0],[400,0,799,199,0,255,0],[0,200,399,399,0,0,255],[400,200,799,399,255,255,0]] as [$x1,$y1,$x2,$y2,$r,$g,$b]) {
            imagefilledrectangle($image,$x1,$y1,$x2,$y2,imagecolorallocate($image,$r,$g,$b));
        }
        ob_start();imagejpeg($image,null,92);$jpeg=ob_get_clean();imagedestroy($image);
        $make="PRIVATE_CAMERA\0";$gpsOffset=50+strlen($make);
        $tiff='II'.pack('vV',42,8).pack('v',3)
            .pack('vvVv',0x112,3,1,$orientation)."\0\0"
            .pack('vvVV',0x10f,2,strlen($make),50)
            .pack('vvVV',0x8825,4,1,$gpsOffset).pack('V',0).$make
            .pack('v',1).pack('vvV',1,2,2)."N\0\0\0".pack('V',0);
        $exif="Exif\0\0".$tiff;
        return substr($jpeg,0,2)."\xff\xe1".pack('n',strlen($exif)+2).$exif.substr($jpeg,2);
    }

}
