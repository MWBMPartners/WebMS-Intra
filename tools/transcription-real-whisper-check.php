<?php
declare(strict_types=1);
/**
 * 🎙️ tools/transcription-real-whisper-check.php — OPTIONAL: run the portal's local
 * transcription against a REAL whisper.cpp, not the stand-in the self-test uses (#1176).
 *
 * Why it exists: transcription-pages-selftest.php proves the portal's own side (which program
 * it picks, no shell, private folder, cleanup) with a stand-in `whisper-cli` written from
 * whisper.cpp's documentation. Only this check proves the real program accepts the options the
 * portal passes and that its JSON is read correctly. First run 6 December 2026: whisper.cpp 1.9.6
 * from Homebrew, ggml-base.en.bin, languages `en` and `auto` — both passed.
 *
 * Not run by any workflow (GitHub's runners have neither the program nor a model). Run by hand
 * before a release that touches transcription:
 *   SELFTEST_WHISPER_CLI=/opt/homebrew/bin/whisper-cli SELFTEST_WHISPER_MODEL=/path/ggml-base.en.bin \
 *   SELFTEST_WHISPER_WAV=/path/speech.wav php tools/transcription-real-whisper-check.php
 * (macOS: `say -o t.aiff "Welcome to church"; ffmpeg -i t.aiff -ar 16000 -ac 1 t.wav`.)
 *
 * @package WebMS-Intra   @copyright All Rights Reserved — MWBM Partners Ltd
 */
require dirname(__DIR__) . '/web/_core/Transcription.php';

$cli = (string) getenv('SELFTEST_WHISPER_CLI');
$model = (string) getenv('SELFTEST_WHISPER_MODEL');
$wav = (string) getenv('SELFTEST_WHISPER_WAV');
if ($cli === '' || $model === '' || $wav === '') {
    fwrite(STDERR, "SKIPPED: set SELFTEST_WHISPER_CLI, SELFTEST_WHISPER_MODEL and SELFTEST_WHISPER_WAV.\n");
    exit(2);
}
$m = new ReflectionMethod(Portal\Core\Transcription::class, 'localTranscribe');
$bad = 0;
foreach (['en', 'auto'] as $lang) {
    $r = $m->invoke(null, ['language' => $lang, 'local' => ['binPath' => $cli, 'modelPath' => $model]], $wav);
    $ok = ($r['ok'] ?? false) === true && trim((string) ($r['text'] ?? '')) !== '' && count((array) ($r['segments'] ?? [])) > 0;
    echo ($ok ? 'PASS' : 'FAIL') . " language=$lang\n";
    $bad += $ok ? 0 : 1;
}
exit($bad === 0 ? 0 : 1);
