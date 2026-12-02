<?php

namespace Database\Seeders;

use App\Services\CloudAssetStorageService;
use App\Services\ListingImageService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class DohaCapacityFixture
{
    public function seed(): array
    {
        $ci = app()->environment('testing') && getenv('GITHUB_ACTIONS') === 'true'
            && getenv('AQER_CAPACITY_DISPOSABLE') === '20261025' && getenv('DB_HOST') === '127.0.0.1';
        $doha = app()->environment('staging') && getenv('CLOUD_RUN_JOB') === 'aqer-doha-bootstrap'
            && getenv('AQER_DOHA_CAPACITY') === 'true' && str_starts_with((string) getenv('DB_HOST'), '/cloudsql/')
            && config('services.uat_storage_provider') === 'gcs';
        if ((! $ci && ! $doha) || getenv('DB_URL')) {
            throw new RuntimeException('Rejected a non-disposable capacity environment.');
        }

        $db = DB::connection();
        if ($db->getDriverName() !== 'pgsql' || $db->getDatabaseName() !== 'aqer_capacity') {
            throw new RuntimeException('Expected the isolated PostgreSQL capacity database.');
        }

        $db->transaction(function () use ($db, $doha): void {
            $db->statement('SELECT pg_advisory_xact_lock(36141, 10000)');
            if ($db->table('users')->exists() || $db->table('properties')->exists()) {
                if ($doha && $db->table('users')->count() === 50
                    && $db->table('users')->where('email', 'like', 'capacity-%@example.invalid')->count() === 50
                    && $db->table('properties')->count() === 10000
                    && $db->table('properties')->where('title', 'like', 'مكتب اصطناعي للسعة %')->count() === 10000) {
                    return;
                }
                throw new RuntimeException('Capacity database contains unrelated data.');
            }

            $now = now()->format('Y-m-d H:i:s');
            $users = [];
            for ($i = 0; $i < 50; $i++) $users[] = ['name'=>'Synthetic capacity '.$i,
                'email'=>'capacity-'.$i.'@example.invalid','password'=>'no-login-capacity-fixture',
                'account_status'=>'active','phone_verified_at'=>$now,'profile_completed_at'=>$now,
                'created_at'=>$now,'updated_at'=>$now];
            $db->table('users')->insert($users);
            $owners = $db->table('users')->orderBy('id')->pluck('id')->all();
            for ($offset = 0; $offset < 10000; $offset += 500) {
                $rows = [];
                for ($i = $offset; $i < $offset + 500; $i++) $rows[] = [
                    'user_id'=>$owners[$i % 50],'title'=>'مكتب اصطناعي للسعة '.$i,
                    'description'=>'بيانات CI اصطناعية فقط','purpose'=>$i % 2 ? 'rent' : 'sale',
                    'type'=>'office','price'=>75000 + $i,'monthly_rent'=>$i % 2 ? 75000 : null,
                    'currency'=>'YER','area_m2'=>65,'address'=>'إب حاضنة سعة اصطناعية',
                    'latitude'=>15.123456 + intdiv($i,100)*.0002,'longitude'=>44.654321 + ($i % 100)*.0002,
                    'status'=>'published','review_status'=>'approved','availability_status'=>'available',
                    'published_at'=>$now,'created_at'=>$now,'updated_at'=>$now,
                ];
                $db->table('properties')->insert($rows);
            }
            $ids = $db->table('properties')->orderBy('id')->pluck('id')->all();
            foreach (array_chunk($ids,500) as $chunk) {
                $rows = [];
                foreach ($chunk as $id) foreach ([0,1] as $n) $rows[] = ['property_id'=>$id,
                    'path'=>'listing-originals/capacity/'.$id.'-'.$n.'.jpg','sort_order'=>$n,
                    'is_primary'=>$n === 0,'created_at'=>$now,'updated_at'=>$now];
                $db->table('property_images')->insert($rows);
            }
        });

        $path = (string) $db->table('property_images')->orderBy('id')->value('path');
        $this->writeThumbnailFixture($path);

        $db->statement('ANALYZE properties');
        $db->statement('ANALYZE property_images');
        $plan = $db->selectOne("EXPLAIN (ANALYZE, BUFFERS, FORMAT JSON) SELECT id FROM properties WHERE status='published' AND location IS NOT NULL AND ST_DWithin(location,ST_SetSRID(ST_MakePoint(44.654321,15.123456),4326)::geography,100) ORDER BY id DESC LIMIT 20");
        return ['scope'=>'Disposable PostgreSQL only; no UAT capacity claim',
            'properties'=>$db->table('properties')->count(),'owners'=>$db->table('users')->count(),
            'photo_metadata'=>$db->table('property_images')->count(),
            'cloud_storage_tested'=>$doha,'synthetic_image_prepared'=>true,
            'spatial_explain'=>json_decode($plan->{'QUERY PLAN'},true)];
    }

    private function writeThumbnailFixture(string $path): void
    {
        if (! preg_match('~^listing-originals/capacity/\d+-0\.jpg$~D', $path)) {
            throw new RuntimeException('Unexpected synthetic listing photo path.');
        }

        $image = imagecreatetruecolor(480, 320);
        imagefill($image, 0, 0, imagecolorallocate($image, 38, 115, 87));
        $tmp = tmpfile();
        if ($tmp === false) {
            throw new RuntimeException('Could not prepare a synthetic photo.');
        }
        try {
            if (! imagejpeg($image, $tmp, 80)) {
                throw new RuntimeException('Could not encode the synthetic fixture photo.');
            }
            rewind($tmp);
            $bytes = stream_get_contents($tmp);
            if (! is_string($bytes) || $bytes === '') {
                throw new RuntimeException('Synthetic photo content was unavailable.');
            }
            app(CloudAssetStorageService::class)->writePrivate($path, $bytes, 'image/jpeg');
            app(ListingImageService::class)->prepareVariants($path);
        } finally {
            fclose($tmp);
        }
    }
}
