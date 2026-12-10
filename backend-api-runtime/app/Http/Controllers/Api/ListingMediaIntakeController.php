<?php

namespace App\Http\Controllers\Api;

use App\Services\ListingEditorDraftService;
use App\Services\ListingMediaIntake;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ListingMediaIntakeController
{
    public function __construct(private readonly ListingMediaIntake $intake) {}

    public function issue(Request $request, string $key, string $imageKey)
    {
        abort_unless(ListingMediaIntake::enabled() && Str::isUuid($imageKey),404);
        $input=$request->validate([
            'sha256'=>['required','regex:/^[a-f0-9]{64}$/D'],
            'size'=>['required','integer','min:1','max:'.config('listing_media.max_bytes')],
            'mime'=>['required','in:'.implode(',',ListingMediaIntake::MIMES)],
        ]);
        $input['size']=(int)$input['size'];
        return response()->json(['data'=>$this->intake->issue($request->user(),$key,$imageKey,$input,$request->header('Origin'))])
            ->header('Cache-Control','private, no-store');
    }

    public function offset(Request $request, string $key, string $imageKey)
    {
        abort_unless(ListingMediaIntake::enabled() && Str::isUuid($imageKey),404);
        return response()->json(['data'=>['offset'=>$this->intake->offset($request->user(),$key,$imageKey)]])
            ->header('Cache-Control','private, no-store');
    }

    public function complete(Request $request, string $key, string $imageKey)
    {
        abort_unless(ListingMediaIntake::enabled() && Str::isUuid($imageKey),404);
        $data=$this->intake->complete($request->user(),$key,$imageKey);
        return response()->json(['data'=>$data],in_array($data['status'],['received','processing'],true)?202:200)
            ->header('Cache-Control','private, no-store');
    }

    public function cancel(Request $request, string $key, string $imageKey)
    {
        abort_unless(ListingMediaIntake::enabled() && Str::isUuid($imageKey),404);
        $draft=$this->intake->cancel($request->user(),$key,$imageKey);
        return response()->json(['data'=>app(ListingEditorDraftService::class)->present($draft)])
            ->header('Cache-Control','private, no-store');
    }
}
