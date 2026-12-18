<?php

declare(strict_types=1);

/**
 * Isolated synthetic compatibility/quality/performance probe.
 * No Laravel application boot, database, network, persisted logs or production data.
 *
 * Usage from any directory:
 * php docs/fixtures/content-moderation-puretext-benchmark.php \
 *   --pure-text=/path/to/reviewed/pure-text [--out=/tmp/comparison.json]
 *
 * The four upstream files below are checked by SHA-256 before loading.
 * PureText is not installed in the project's Composer dependency tree.
 */

$options = getopt('', ['pure-text:', 'out:']);
$pureTextPath = isset($options['pure-text']) && is_string($options['pure-text'])
    ? realpath($options['pure-text']) : false;
if ($pureTextPath === false || !is_dir($pureTextPath)) {
    fwrite(STDERR, "Supply --pure-text=/path/to/the/reviewed/PureText/checkout.\n");
    exit(2);
}
$repository = dirname(__DIR__, 2);
$vendor = $repository.'/backend-api-runtime/vendor/autoload.php';
if (!is_file($vendor)) {
    fwrite(STDERR, "Install backend-api-runtime dependencies from the existing Composer lock first.\n");
    exit(2);
}
$upstreamFiles = [
    'src/Contracts/TextFilterInterface.php' => 'e54a45e7227738a8bfe851a19435d6e199e199ee9c28691b0a0f8c9d84840fb9',
    'src/Services/PureTextFilterService.php' => 'e8a57eeb991c3880e69231306f51d7633431857ba89f9a55f6c5ef19a8589922',
    'src/Middleware/PureTextMiddleware.php' => '6ded21dc2acefa2da02d443ac37f77dd652e3d6d584d479b31bb808ee74a77f1',
    'config/badwords.php' => '37176fbd5c4330f5248efaf31b422fedbc6aadd2be614ee724e0c463e5552f92',

];
foreach ($upstreamFiles as $relativePath => $expectedHash) {
    $path = $pureTextPath.'/'.$relativePath;
    if (!is_file($path) || hash_file('sha256', $path) !== $expectedHash) {
        fwrite(STDERR, "The PureText checkout does not match the reviewed pinned files.\n");
        exit(2);
    }
}
require $vendor;
require $pureTextPath.'/src/Contracts/TextFilterInterface.php';
require $pureTextPath.'/src/Services/PureTextFilterService.php';
require $pureTextPath.'/src/Middleware/PureTextMiddleware.php';

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use YasserElgammal\PureText\Services\PureTextFilterService;
use YasserElgammal\PureText\Middleware\PureTextMiddleware;
use App\Services\ContentModeration\ContentModerationEngine;

$app = new Container;
Container::setInstance($app);
Facade::setFacadeApplication($app);
$defaults = require $pureTextPath.'/config/badwords.php';
$config = new Repository(['badwords'=>$defaults]);
$app->instance('config', $config);
$logger = new class {
    public array $entries = [];
    public function warning($message, $context = []): void { $this->entries[] = ['message'=>$message,'context'=>$context]; }
};
$app->instance('log', $logger);
$phpWarnings = [];
set_error_handler(function ($severity, $message) use (&$phpWarnings) {
    $phpWarnings[] = preg_replace('/offset \d+/', 'offset N', $message);
    return true;
});

function measured(callable $fn, int $count = 1): array {
    $times = []; $result = null;
    for ($i=0; $i<$count; $i++) {
        $start = hrtime(true); $result = $fn(); $times[] = (hrtime(true)-$start)/1e6;
    }
    sort($times);
    return ['median_ms'=>$times[(int) floor(count($times)/2)], 'max_ms'=>max($times), 'iterations'=>$count, 'result'=>$result];
}

$cases = [
    ['ordinary_arabic', 'شقة واسعة للإيجار في صنعاء، قريبة من المدرسة.', ['scam','نصب'], [], false],
    ['literal_english', 'This is a scam.', ['scam'], [], true],
    ['literal_arabic_diacritics', 'نَصْب', ['نصب'], [], true],
    ['zero_width_evasion', "ن\u{200B}صب", ['نصب'], [], true],
    ['whole_word_suffix_arabic', 'scamشقة', ['scam'], [], false],
    ['whole_word_prefix_arabic', 'شقةscam', ['scam'], [], false],
    ['whole_word_ascii', 'scammer', ['scam'], [], false],
    ['arabic_space_context', 'مكافحة النصب ومكافحة الاحتيال', ['النصب'], ['مكافحة النصب'], false],
    ['exception_does_not_cover_later_match', 'مكافحة النصب ثم النصب', ['النصب'], ['مكافحة النصب'], true],
    ['normalized_exception', 'مكافحة النَّصْب', ['النصب'], ['مكافحة النصب'], false],
    ['presentation_forms', 'ﻧﺼﺐ', ['نصب'], [], true],
    ['nonword_unicode_boundary', 'scam!شقة', ['scam'], [], true],
    ['dialect_literal', 'يا نصاب', ['يا نصاب'], [], true],
];
$quality = [];
foreach ($cases as [$id,$text,$words,$exceptions,$expected]) {
    $config->set('badwords', array_replace($defaults, ['words'=>$words,'whitelist'=>$exceptions]));
    $pure = new PureTextFilterService;
    $pureValue = $pure->containsBadWords($text);
    $rules=[];
    foreach ($words as $i=>$word) $rules[]=['id'=>'rule_'.$i,'kind'=>'literal','pattern'=>$word,'language'=>'ar-YE','action'=>'block'];
    foreach ($exceptions as $i=>$word) $rules[]=['id'=>'exception_'.$i,'kind'=>'exception','pattern'=>$word,'language'=>'ar-YE','action'=>'allow'];
    $local=(new ContentModerationEngine($rules))->evaluate($text);
    $quality[]=['case'=>$id,'expected_flag'=>$expected,'puretext_flag'=>$pureValue,
        'local_action'=>$local->action,'puretext_matches_expectation'=>$pureValue===$expected,
        'local_matches_expectation'=>($local->action==='block')===$expected];
}

$bench=[];
$text=str_repeat('شقة للإيجار في صنعاء قريبة من الخدمات، مساحة واسعة وسعر واضح. ', 12);
foreach ([100,1000,5000] as $count) {
    $words=[];$rules=[];
    for($i=0;$i<$count;$i++) {
        $word='policyword'.str_pad((string)$i,5,'0',STR_PAD_LEFT);$words[]=$word;
        $rules[]=['id'=>'r'.$i,'kind'=>'literal','pattern'=>$word,'language'=>'en','action'=>'block'];
    }
    $warningsBefore=count($phpWarnings);$logsBefore=count($logger->entries);
    $config->set('badwords',array_replace($defaults,['words'=>$words]));
    $pure=new PureTextFilterService;
    $cold=measured(fn()=> $pure->containsBadWords($text));
    $warm=measured(fn()=> $pure->containsBadWords($text),10);
    $begin=hrtime(true);$local=new ContentModerationEngine($rules);$build=(hrtime(true)-$begin)/1e6;
    $localWarm=measured(fn()=> $local->evaluate($text)->action,10);
    $bench[]=['dictionary_count'=>$count,'text_bytes'=>strlen($text),'puretext_default_cold'=>$cold,
        'puretext_default_warm'=>$warm,'puretext_warning_count'=>count($phpWarnings)-$warningsBefore,
        'puretext_log_count'=>count($logger->entries)-$logsBefore,'local_build_ms'=>$build,'local_warm'=>$localWarm];
    // A supported configuration adjustment is measured separately, never disguised as default behavior.
    $config->set('badwords.pattern_chunk_size',25);$pure=new PureTextFilterService;
    $warningsBefore=count($phpWarnings);$logsBefore=count($logger->entries);
    $bench[array_key_last($bench)]['puretext_chunk25_cold']=measured(fn()=> $pure->containsBadWords($text));
    $bench[array_key_last($bench)]['puretext_chunk25_warm']=measured(fn()=> $pure->containsBadWords($text),10);
    $bench[array_key_last($bench)]['puretext_chunk25_warning_count']=count($phpWarnings)-$warningsBefore;
    $bench[array_key_last($bench)]['puretext_chunk25_log_count']=count($logger->entries)-$logsBefore;
    $config->set('badwords.pattern_chunk_size',1);$pure=new PureTextFilterService;
    $warningsBefore=count($phpWarnings);$logsBefore=count($logger->entries);
    $bench[array_key_last($bench)]['puretext_chunk1_cold']=measured(fn()=> $pure->containsBadWords($text));
    $bench[array_key_last($bench)]['puretext_chunk1_warm']=measured(fn()=> $pure->containsBadWords($text),10);
    $bench[array_key_last($bench)]['puretext_chunk1_warning_count']=count($phpWarnings)-$warningsBefore;
    $bench[array_key_last($bench)]['puretext_chunk1_log_count']=count($logger->entries)-$logsBefore;
}

$config->set('badwords',array_replace($defaults,['words'=>['syntheticprobe']]));
$middleware=new PureTextMiddleware(new PureTextFilterService);
$request=Illuminate\Http\Request::create('/local-synthetic','POST',['password'=>'syntheticprobe','token'=>'syntheticprobe','description'=>'syntheticprobe']);
$middleware->handle($request,fn()=> new Symfony\Component\HttpFoundation\Response('ok'));
$privacy=['default_middleware_mutates_password'=>$request->input('password')!=='syntheticprobe',
    'default_middleware_mutates_token'=>$request->input('token')!=='syntheticprobe',
    'default_middleware_mutates_description'=>$request->input('description')!=='syntheticprobe',
    'runtime_log_context_keys'=>array_values(array_unique(array_merge(...array_map(fn($row)=>array_keys($row['context']),$logger->entries)) ?: []))];

$candidateFiles = [];
foreach (glob($repository.'/backend-api-runtime/app/Services/ContentModeration/*.php') as $path) {
    $candidateFiles[str_replace($repository.'/', '', $path)] = hash_file('sha256', $path);
}
$candidateConfig = 'backend-api-runtime/config/content_moderation.php';
$candidateFiles[$candidateConfig] = hash_file('sha256', $repository.'/'.$candidateConfig);
ksort($candidateFiles);

$report=['harness_sha256'=>hash_file('sha256', __FILE__), 'upstream_file_sha256'=>$upstreamFiles,
    'candidate_file_sha256'=>$candidateFiles, 'upstream_commit'=>'b6228b52f54e6245cdcb33c888927fefa8cd6cc5','upstream_version'=>'2.2.0',
    'php'=>PHP_VERSION,'laravel'=>Illuminate\Foundation\Application::VERSION,'pcre'=>PCRE_VERSION,
    'quality'=>$quality,'benchmark'=>$bench,'privacy_probe'=>$privacy,
    'unique_php_warnings'=>array_values(array_unique($phpWarnings)),
    'limitations'=>['Synthetic corpus; not real-world accuracy measurement.','Warm timings on this host only; no throughput or device claim.','Local literal matcher intentionally does not infer leetspeak/spaced-letter offenses; policy dictionary/regex must be explicitly approved.','Package not installed in application dependency tree.']];
$json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
if (isset($options['out']) && is_string($options['out'])) {
    if (file_put_contents($options['out'], $json) === false) {
        fwrite(STDERR, "Could not write the requested result file.\n");
        exit(2);
    }
} else {
    fwrite(STDOUT, $json);
}
fwrite(STDERR, json_encode([
    'quality_cases' => count($quality),
    'puretext_expected' => count(array_filter($quality, fn ($case) => $case['puretext_matches_expectation'])),
    'local_expected' => count(array_filter($quality, fn ($case) => $case['local_matches_expectation'])),
    'benchmarks' => count($bench),
], JSON_THROW_ON_ERROR).PHP_EOL);
