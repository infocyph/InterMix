<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Container;

use Infocyph\InterMix\DI\Support\DebugTracer;
use Infocyph\InterMix\DI\Support\TraceLevelEnum;
use stdClass;
use WeakReference;

it('bounds diagnostic entries and distinct dependency edges without dropping existing edge increments', function (): void {
    $tracer = new DebugTracer(TraceLevelEnum::Verbose);
    for ($index = 0; $index < 4200; ++$index) {
        $tracer->push('entry-' . $index);
        $tracer->recordDependency('root', 'service-' . $index);
    }
    $tracer->recordDependency('root', 'service-0');

    expect($tracer->retentionStats())->toBe([
        'entries' => 4096,
        'edges' => 4096,
        'active_spans' => 0,
        'dropped_entries' => 104,
        'dropped_edges' => 104,
        'dropped_spans' => 0,
    ]);
    $graph = $tracer->dependencyGraph(true);
    expect($graph['edges'])->toHaveCount(4096)
        ->and($graph['edges'][0]['count'])->toBe(2)
        ->and($tracer->retentionStats()['dropped_edges'])->toBe(0)
        ->and($tracer->retentionStats()['dropped_entries'])->toBe(104);
    expect($tracer->toArray())->toHaveCount(4096)
        ->and($tracer->retentionStats()['entries'])->toBe(0)
        ->and($tracer->retentionStats()['dropped_entries'])->toBe(0);
});

it('bounds concurrent open spans without retaining caller objects', function (): void {
    $tracer = new DebugTracer(TraceLevelEnum::Verbose);
    $payload = new stdClass();
    $weak = WeakReference::create($payload);
    $finish = $tracer->beginSpan('payload', context: ['payload' => $payload]);
    unset($payload);

    for ($index = 0; $index < 300; ++$index) {
        $tracer->beginSpan('pending-' . $index);
    }
    expect($tracer->retentionStats()['active_spans'])->toBe(256)
        ->and($tracer->retentionStats()['dropped_spans'])->toBe(45)
        ->and($weak->get())->toBeNull();

    $tracer->clear();
    expect($weak->get())->toBeNull();
    $finish();
    expect($tracer->retentionStats())->toBe([
        'entries' => 0,
        'edges' => 0,
        'active_spans' => 0,
        'dropped_entries' => 0,
        'dropped_edges' => 0,
        'dropped_spans' => 0,
    ]);
});

it('bounds trace text and stores only redacted diagnostic context', function (): void {
    $tracer = new DebugTracer(TraceLevelEnum::Verbose);
    $oversized = str_repeat('X', 1024);
    $flag = false;
    $tracer->push($oversized, context: [
        'authorization' => 'private credential',
        'caption' => $oversized,
        'payload' => ['nested' => 'private payload'],
        'flag' => &$flag,
    ]);
    $flag = true;
    $tracer->recordDependency($oversized, 'leaf');
    $stats = $tracer->retentionStats();
    $events = $tracer->toArray();
    $event = $events[0];

    expect($event['msg'])->toHaveLength(512)
        ->and($event['ctx']['caption'])->toHaveLength(192)
        ->and($event['ctx']['authorization'])->toBe('[redacted]')
        ->and($event['ctx']['payload'])->toBe('[array]')
        ->and($event['ctx']['flag'])->toBeFalse()
        ->and($stats['dropped_edges'])->toBe(1)
        ->and($flag)->toBeTrue();
});

it('does not conflate dependency edges containing delimiter characters', function (): void {
    $tracer = new DebugTracer(TraceLevelEnum::Verbose);
    $tracer->recordDependency('a|b', 'c', 'service');
    $tracer->recordDependency('a', 'b|c', 'service');

    expect($tracer->dependencyGraph()['edges'])->toBe([
        ['from' => 'a|b', 'to' => 'c', 'type' => 'service', 'count' => 1],
        ['from' => 'a', 'to' => 'b|c', 'type' => 'service', 'count' => 1],
    ]);
});
