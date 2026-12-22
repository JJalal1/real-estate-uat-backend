<?php
namespace App\Console\Commands;

use App\Models\InfrastructureInvitation;
use App\Models\User;
use App\Services\InfrastructureInvitations;
use Illuminate\Console\Command;

class ManageInfrastructureInvitation extends Command
{
    protected $signature='infrastructure:invitation {user?} {--subject=} {--claim-owner} {--private-output=} {--revoke=}';
    protected $description='Issue or revoke a short-lived, Google-subject-bound administrative read invitation';
    public function handle(InfrastructureInvitations $service): int
    {
        if ($id=$this->option('revoke')) {
            $service->revoke(InfrastructureInvitation::findOrFail($id)); $this->info('Invitation revoked.'); return self::SUCCESS;
        }
        $path=(string)$this->option('private-output');
        $directory=realpath(dirname($path));
        if (!$directory || str_starts_with(strtolower($directory.DIRECTORY_SEPARATOR),strtolower(realpath(base_path()).DIRECTORY_SEPARATOR)) || is_file($path)) {
            $this->error('Choose a new private file outside the source and public directory.'); return self::FAILURE;
        }
        $user=User::findOrFail($this->argument('user'));
        $file=fopen($path,'x');
        if (!$file) throw new \RuntimeException('Private output unavailable.');
        chmod($path,0600);
        try {
            $record=$service->issue($user,(string)$this->option('subject'),(bool)$this->option('claim-owner'));
            $bytes=json_encode($record,JSON_THROW_ON_ERROR);
            if (fwrite($file,$bytes)!==strlen($bytes)) {
                $service->revoke(InfrastructureInvitation::findOrFail($record['id']));
                throw new \RuntimeException('Private output incomplete; invitation revoked.');
            }
        } catch (\Throwable $error) {
            fclose($file); unlink($path); throw $error;
        }
        fclose($file);
        $this->info('Invitation saved privately; no channel verification was changed.');
        return self::SUCCESS;
    }
}
