<?php

declare(strict_types=1);

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with TYPO3 source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace Causal\Theodia\Tests\Unit\Service;

use Causal\Theodia\Service\TheodiaOrg;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Unit test cases for class \Causal\Theodia\Service\TheodiaOrg.
 */
class TheodiaOrgTest extends UnitTestCase
{
    private TheodiaOrg $subject;

    protected function setUp(): void
    {
        parent::setUp();
        $this->subject = new TheodiaOrg(self::createStub(EventDispatcherInterface::class));
    }

    #[Test]
    public function noCalendarMeansNoEvents(): void
    {
        self::assertSame([], $this->subject->getEventsByCalendars([]));
    }

    #[Test]
    #[DataProvider('romanNumeralProvider')]
    public function centuriesAreConvertedToRomanNumerals(int $number, string $expected): void
    {
        $method = new \ReflectionMethod(TheodiaOrg::class, 'numberToRomanRepresentation');

        self::assertSame($expected, $method->invoke($this->subject, $number));
    }

    public static function romanNumeralProvider(): array
    {
        return [
            'I' => [1, 'I'],
            'IV' => [4, 'IV'],
            'IX' => [9, 'IX'],
            'XII' => [12, 'XII'],
            'XIX' => [19, 'XIX'],
            'XXI' => [21, 'XXI'],
            'MCMXC' => [1990, 'MCMXC'],
        ];
    }

    #[Test]
    public function eventsPayloadFiltersOnCalendarsAndPageSize(): void
    {
        $method = new \ReflectionMethod(TheodiaOrg::class, 'prepareEventsPayload');

        $payload = $method->invoke($this->subject, [3, 7], '2026-03-14', 25);

        self::assertSame('Events', $payload[0]['operationName']);
        self::assertSame(25, $payload[0]['variables']['pagination']['pageSize']);
        $conditions = $payload[0]['variables']['filter']['groups'][0]['conditions'];
        self::assertSame([3, 7], $conditions[2]['calendar']['in']['values']);
    }

    #[Test]
    public function eventsPayloadStartsOnRequestedDayBeforeEightInTheMorning(): void
    {
        $method = new \ReflectionMethod(TheodiaOrg::class, 'prepareEventsPayload');

        for ($i = 0; $i < 20; $i++) {
            $payload = $method->invoke($this->subject, [1], '2026-03-14', 10);
            $startDate = $payload[0]['variables']['filter']['groups'][0]['conditions'][1]['start']['greaterOrEqual']['value'];

            self::assertMatchesRegularExpression('/^2026-03-14T0[0-7]:[0-5]\d:[0-5]\dZ$/', $startDate);
        }
    }

    #[Test]
    public function requestIsSignedWithHmacOfTimestampAndPayload(): void
    {
        $method = new \ReflectionMethod(TheodiaOrg::class, 'sign');
        $before = time();

        $header = $method->invoke($this->subject, $this->createSite('secret'), '{"query":"x"}');

        $after = time();
        self::assertSame(1, preg_match('/^X-Signature: v1\.(\d+)\.([0-9a-f]{64})$/', $header, $matches));
        self::assertGreaterThanOrEqual($before, (int)$matches[1]);
        self::assertLessThanOrEqual($after, (int)$matches[1]);
        self::assertSame(hash_hmac('sha256', $matches[1] . '{"query":"x"}', 'secret'), $matches[2]);
    }

    #[Test]
    public function signingWithoutApiKeyFails(): void
    {
        $method = new \ReflectionMethod(TheodiaOrg::class, 'sign');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionCode(1758789702);

        $method->invoke($this->subject, $this->createSite(null), '{}');
    }

    private function createSite(?string $apiKey): Site
    {
        $configuration = $apiKey !== null ? ['tx_theodia_api_key' => $apiKey] : [];
        $site = self::createStub(Site::class);
        $site->method('getConfiguration')->willReturn($configuration);

        return $site;
    }
}
