<?php

declare(strict_types=1);

namespace TakumiDev\SyncScenarios\Tests;

use Example\OrderApi;
use Example\OrderImporter;
use Example\OrderStore;
use Example\ReceiptSender;
use Example\OrderSyncJob;
use PHPUnit\Framework\TestCase;
use TakumiDev\SyncScenarios\SyncReport;
use TakumiDev\SyncScenarios\SyncScenario;

require_once __DIR__ . '/../examples/OrderImporter.php';
require_once __DIR__ . '/../examples/OrderSyncJob.php';

final class InMemoryOrderStore implements OrderStore
{
    private array $rows = [];
    public array $saved = [];

    public function insertIfNew(array $order): bool
    {
        $id = $order['id'];
        if (isset($this->rows[$id])) {
            return false;
        }
        $this->rows[$id] = $order;
        $this->saved[] = $id;
        return true;
    }
}

final class RecordingReceiptSender implements ReceiptSender
{
    public array $sent = [];

    public function send(string $orderId): void
    {
        $this->sent[] = $orderId;
    }
}

final class OrderImportTest extends TestCase
{
    private const EXPECTED = ['A', 'B', 'C', 'D'];
    private const PAGES = [
        [['id' => 'A'], ['id' => 'B']],
        [['id' => 'C'], ['id' => 'D']],
    ];

    private InMemoryOrderStore $store;
    private RecordingReceiptSender $mailer;
    private OrderImporter $importer;

    protected function setUp(): void
    {
        $this->store = new InMemoryOrderStore();
        $this->mailer = new RecordingReceiptSender();
        $this->importer = new OrderImporter($this->store, $this->mailer);
    }

    public function testWithPhpUnit(): void
    {
        foreach ([self::PAGES[0], self::PAGES[0], self::PAGES[1]] as $page) {
            $this->importer->importPage($page);
        }
        self::assertEquals(self::EXPECTED, $this->store->saved);
        self::assertEquals(self::EXPECTED, $this->mailer->sent);
    }

    // Call the importer and return only events added by this page.
    private function recordPage(array $page): array
    {
        $writes = count($this->store->saved);
        $sends = count($this->mailer->sent);
        $this->importer->importPage($page);

        return [
            'saved' => array_slice($this->store->saved, $writes),
            'effects' => ['receipt' => array_slice($this->mailer->sent, $sends)],
        ];
    }

    public function testWithSyncScenarios(): void
    {
        $scenario = SyncScenario::fromPages(
            self::PAGES,
            idOf: fn (array $order) => $order['id'],
            expected: self::EXPECTED,
        );
        $report = $scenario->run(
            $this->recordPage(...),
            replayAfter: [1],
            channels: ['receipt'],
        );
        self::assertTrue($report->isClean(), $report->summary());
        self::assertSame(['A', 'B'], $report->fetched->repeated);
    }

    public function testMatchingLogsCanBothMissAnOrder(): void
    {
        // The API skips C, so both logs agree despite the missing order.
        $pages = [self::PAGES[0], [['id' => 'D']]];
        $report = SyncScenario::fromPages(
            $pages,
            idOf: fn (array $order) => $order['id'],
            expected: self::EXPECTED,
        )->run($this->recordPage(...), channels: ['receipt']);

        self::assertSame($this->store->saved, $this->mailer->sent);
        self::assertSame(['C'], $report->fetched->missing);
        self::assertSame(['C'], $report->saved->missing);
        self::assertSame(['C'], $report->effects['receipt']->missing);
    }

    public function testRetryAfterApiTimeout(): void
    {
        $fetched = [];
        $failOnce = true;
        $api = $this->createMock(OrderApi::class);
        $api->expects(self::exactly(4))->method('fetch')->willReturnCallback(
            static function (?string $cursor) use (&$fetched, &$failOnce): array {
                if ($cursor === 'after-B' && $failOnce) {
                    $failOnce = false;
                    throw new \RuntimeException('API timeout');
                }

                $page = match ($cursor) {
                    null => ['orders' => self::PAGES[0], 'next_cursor' => 'after-B'],
                    'after-B' => ['orders' => self::PAGES[1], 'next_cursor' => null],
                };
                array_push($fetched, ...array_column($page['orders'], 'id'));
                return $page;
            }
        );

        $job = new OrderSyncJob($api, $this->importer);
        try {
            $job->run();
            self::fail('Expected a timeout on page two.');
        } catch (\RuntimeException $e) {
            self::assertSame('API timeout', $e->getMessage());
        }

        // Retry without clearing the write or receipt log.
        $job->run();
        $report = SyncReport::compare(
            expected: self::EXPECTED,
            fetched: $fetched,
            saved: $this->store->saved,
            effects: ['receipt' => $this->mailer->sent],
        );
        self::assertTrue($report->isClean(), $report->summary());
        self::assertSame(['A', 'B'], $report->fetched->repeated);
    }

    public function testTwoLegitimateRevisionsOfOneOrderUseCompositeIds(): void
    {
        $pages = [
            [['id' => 'A', 'revision' => 1], ['id' => 'B', 'revision' => 1]],
            [['id' => 'A', 'revision' => 2]],
        ];
        $keyOf = static fn (array $order): string => $order['id'] . ':v' . $order['revision'];
        $seen = [];

        $report = SyncScenario::fromPages(
            $pages,
            idOf: $keyOf,
            expected: ['A:v1', 'A:v2', 'B:v1'],
        )->run(
            static function (array $page) use ($keyOf, &$seen): array {
                $saved = [];
                $sent = [];
                foreach ($page as $order) {
                    $key = $keyOf($order);
                    if (isset($seen[$key])) {
                        continue;
                    }
                    $seen[$key] = true;
                    $saved[] = $key;
                    $sent[] = $key;
                }

                return ['saved' => $saved, 'effects' => ['receipt' => $sent]];
            },
            replayAfter: [1],
            channels: ['receipt'],
        );

        self::assertTrue($report->isClean(), $report->summary());
        self::assertSame(['A:v1', 'B:v1'], $report->fetched->repeated);
    }
}
