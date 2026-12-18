<?php

namespace App\Services;

use App\Models\CloudTaskEvent;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CloudTaskTransport
{
    public function __construct(private readonly GoogleCloudServiceAccount $account) {}

    public function signature(string $id, int $delivery, bool $video = false): string
    {
        $key = (string) config($video ? 'listing_video.signing_key' : 'cloud_events.signing_key');
        if (!$this->hasSigningKey($video)) throw new RuntimeException('Cloud task signer is not configured.');
        $scope = $video ? 'aqer-video-task-v1' : 'aqer-task-v1';
        return hash_hmac('sha256', "$scope\n$id\n$delivery", $key);
    }

    public function hasSigningKey(bool $video = false): bool
    {
        $key = (string) config($video ? 'listing_video.signing_key' : 'cloud_events.signing_key');
        $appKey = (string) config('app.key');
        $raw = str_starts_with($appKey, 'base64:') ? base64_decode(substr($appKey, 7), true) : $appKey;
        return strlen($key) >= 32 && !hash_equals($appKey, $key) && (!is_string($raw) || !hash_equals($raw, $key))
            && (!$video || ! hash_equals((string) config('cloud_events.signing_key'), $key));
    }

    public function send(CloudTaskEvent $event): void
    {
        $project = (string) config('cloud_events.project');
        $region = (string) config('cloud_events.region');
        $video = $event->isVideo();
        $target = $video ? 'listing_video' : 'cloud_events';
        $queue = (string) config($target.'.queue');
        $origin = rtrim((string) config($target.'.worker_origin'), '/');
        $invoker = (string) config($target.'.invoker');
        if ($video && ($queue === config('cloud_events.queue') || $origin === rtrim((string) config('cloud_events.worker_origin'), '/'))) {
            throw new RuntimeException('The video queue and worker must be isolated.');
        }
        if (!preg_match('/^[a-z0-9-]+$/D',$project) || !preg_match('/^[a-z0-9-]+$/D',$region)
            || !preg_match('/^[-\w]+$/D',$queue) || !preg_match('#^https://[a-z0-9-]+(?:\.[a-z0-9-]+)*\.run\.app$#D',$origin)
            || !filter_var($invoker,FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('Cloud Tasks target is not configured.');
        }
        $parent = "projects/$project/locations/$region/queues/$queue";
        $name = $parent.'/tasks/aqer-'.hash('sha256',$event->id.':'.$event->delivery);
        $spec = ['name'=>$name,'dispatchDeadline'=>$video ? '720s' : '180s','httpRequest'=>[
            'httpMethod'=>'POST','url'=>$origin.'/api/internal/cloud-events',
            'headers'=>['Content-Type'=>'application/json','X-Aqer-Event-Signature'=>$this->signature($event->id,$event->delivery,$video)],
            'body'=>base64_encode(json_encode(['id'=>$event->id,'delivery'=>$event->delivery], JSON_THROW_ON_ERROR)),
            'oidcToken'=>['serviceAccountEmail'=>$invoker,'audience'=>$origin],
        ]];
        if ($event->due_at->isFuture()) $spec['scheduleTime']=$event->due_at->utc()->toISOString();
        try {
            $response = Http::withToken($this->account->token())->withoutRedirecting()->connectTimeout(2)->timeout(5)
                ->post('https://cloudtasks.googleapis.com/v2/'.$parent.'/tasks',['task'=>$spec]);
        } catch (\Throwable) {
            throw new RuntimeException('Cloud task submission could not be confirmed.');
        }
        if (!$response->successful() && !($response->status() === 409 && $response->json('error.status') === 'ALREADY_EXISTS')) {
            throw new RuntimeException('Cloud task submission could not be confirmed.');
        }
    }
}
