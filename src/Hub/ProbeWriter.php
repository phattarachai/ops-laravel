<?php

declare(strict_types=1);

namespace Phattarachai\OpsLaravel\Hub;

use Carbon\CarbonImmutable;
use Phattarachai\OpsCore\Alerts\ProbeLevel;
use Phattarachai\OpsLaravel\Buffer\MinuteBuffer;
use Phattarachai\OpsLaravel\Enums\Mode;
use Phattarachai\OpsLaravel\Models\ProbeState;
use Phattarachai\OpsLaravel\Rollup\ProbeStreamRollup;

/** Stores a probe's latest state for the app in scope, or sends it to the hub from a recorder. */
final readonly class ProbeWriter
{
    public function __construct(private MinuteBuffer $buffer) {}

    public function write(string $signal, string $key, ProbeLevel $level, ?float $value, ?string $message): void
    {
        $now = CarbonImmutable::now();
        $message = $message === null ? null : mb_substr($message, 0, 500);

        if (Mode::isRecorder()) {
            $this->buffer->add(ProbeStreamRollup::STREAM, $now, [], members: [
                json_encode(['signal' => $signal, 'key' => $key, 'level' => $level->value, 'value' => $value, 'message' => $message, 'observed_ms' => (int) $now->getTimestampMs()], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
            ]);

            return;
        }

        ProbeState::query()->updateOrCreate(
            ['app' => AppScope::current() ?? AppKey::OWN, 'signal' => $signal, 'key' => $key],
            ['level' => $level, 'value' => $value, 'message' => $message, 'observed_at' => $now],
        );
    }
}
