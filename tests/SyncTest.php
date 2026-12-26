<?php

declare(strict_types=1);

namespace TakumiDev\SyncScenarios\Tests;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use TakumiDev\SyncScenarios\SyncReport;
use TakumiDev\SyncScenarios\SyncScenario;

final class SyncTest extends TestCase
{
    public function testRepeatedReadsAreInformationalByDefault(): void
    {
        $report = SyncReport::compare(['A', 'B'], ['A', 'A', 'B'], ['A', 'B']);
        self::assertTrue($report->isClean(), $report->summary());
        self::assertFalse($report->isClean(allowRepeatedFetches: false));
        self::assertSame(['A'], $report->fetched->repeated);
        self::assertSame('fetched.repeated = ["A"]', $report->summary(false));
    }

    public function testRecordIdsPreserveLeadingZeroesAndHandleGenerators(): void
    {
        $ids = static function (): \Generator {
            yield 0;
            yield '01';
            yield '1';
        };
        $report = SyncReport::compare($ids(), $ids(), ['0', '01', 1]);
        self::assertTrue($report->isClean());
    }

    public function testEmptyRunIsAllowed(): void
    {
        $report = SyncScenario::fromPages([])->run(static fn () => throw new RuntimeException());
        self::assertTrue($report->isClean());
    }

    public function testReplayingAnEmptyPageStillCallsTheHandler(): void
    {
        $calls = [];
        $report = SyncScenario::fromPages([['A'], [], ['B']])
            ->run(static function (array $page) use (&$calls): array {
                $calls[] = $page;

                return ['saved' => $page];
            }, replayAfter: [2]);

        self::assertSame([['A'], [], [], ['B']], $calls);
        self::assertTrue($report->isClean(), $report->summary());
    }

    public function testMissingSourceAndUnexpectedDestinationAreSeparate(): void
    {
        $report = SyncScenario::fromPages([['A'], ['C']], expected: ['A', 'B', 'C'])
            ->run(static fn (array $page): array => ['saved' => [...$page, 'X']]);
        self::assertSame(['B'], $report->fetched->missing);
        self::assertSame(['B'], $report->saved->missing);
        self::assertSame(['X'], $report->saved->unexpected);
        self::assertSame(['X'], $report->saved->repeated);
        self::assertFalse($report->isClean());
    }

    public function testPageReplayCanRepeatEffectsWithoutRepeatingWrites(): void
    {
        $seen = [];
        $report = SyncScenario::fromPages([[['id' => 3]], [], [['id' => 4]]], fn ($r) => $r['id'])
            ->run(function (array $page) use (&$seen): array {
                $ids = array_column($page, 'id');
                $new = array_diff($ids, $seen);
                $seen = [...$seen, ...$new];
                return ['saved' => $new, 'effects' => ['mail' => $ids]];
            }, replayAfter: [1, 1, 2]);
        self::assertTrue($report->saved->isClean());
        self::assertSame(['3'], $report->effects['mail']->repeated);
        self::assertSame('effect.mail.repeated = ["3"]', $report->summary());
        $this->expectException(LogicException::class);
        $report->assertClean();
    }

    public function testUnobservedRequiredChannelFails(): void
    {
        $report = SyncScenario::fromPages([['A']])->run(
            fn ($page) => ['saved' => $page], channels: ['mail']
        );
        self::assertSame(['A'], $report->effects['mail']->missing);
        self::assertFalse($report->isClean());
    }

    public function testInvalidPageFailsBeforeAnyCalls(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SyncScenario::fromPages([['A']])->run(static fn () => throw new RuntimeException(), [2]);
    }

    public function testInvalidIdIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SyncReport::compare([''], [], []);
    }

    public function testMissingHandlerResultIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SyncScenario::fromPages([['A']])->run(fn () => []);
    }

    public function testHandlerErrorsPropagate(): void
    {
        $this->expectException(RuntimeException::class);
        SyncScenario::fromPages([[1]])->run(static fn () => throw new RuntimeException('connection lost'));
    }
}
