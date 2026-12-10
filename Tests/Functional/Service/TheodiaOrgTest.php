<?php

declare(strict_types=1);

/*
 * This file is part of the TYPO3 CMS project.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 3
 * of the License, or any later version.
 *
 * For the full copyright and license information, please read the
 * LICENSE.txt file that was distributed with TYPO3 source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace Causal\Theodia\Tests\Functional\Service;

use Causal\Theodia\Service\TheodiaOrg;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Http\ServerRequest;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Utility\GeneralUtility;
use TYPO3\TestingFramework\Core\Functional\FunctionalTestCase;

/**
 * Functional test cases for class \Causal\Theodia\Service\TheodiaOrg.
 *
 * The THEODIA API is never called: responses are served from the file cache.
 */
class TheodiaOrgTest extends FunctionalTestCase
{
    protected array $testExtensionsToLoad = ['causal/theodia'];

    private string $transientDirectory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->transientDirectory = Environment::getVarPath() . '/transient/';
        GeneralUtility::mkdir_deep($this->transientDirectory);

        $GLOBALS['EXEC_TIME'] = time();
        $site = new Site('test', 1, ['base' => '/', 'tx_theodia_api_key' => 'secret']);
        $GLOBALS['TYPO3_REQUEST'] = (new ServerRequest('https://example.com/'))->withAttribute('site', $site);
    }

    #[Test]
    public function eventsAreFetchedFromCacheAndNormalized(): void
    {
        $this->writeCache('events_1_10', [[
            'data' => ['events' => ['items' => [
                $this->apiEvent(10, 'Messe dominicale', '2026-07-12T08:00:00Z'),
                $this->apiEvent(11, 'Messe (annulée)', '2026-07-13T08:00:00Z'),
            ]]],
        ]]);
        $this->writeCache('place_5', [['data' => ['place' => $this->apiPlace()]]]);

        $events = $this->get(TheodiaOrg::class)->getEventsByCalendars([1], 10);

        self::assertCount(2, $events);
        self::assertSame(10, $events[0]['id']);
        self::assertFalse($events[0]['cancelled']);
        self::assertSame('Messe dominicale', $events[0]['name']);
        self::assertTrue($events[1]['cancelled']);
        self::assertSame('Messe', $events[1]['name']);
        self::assertInstanceOf(\DateTime::class, $events[0]['start']);
        self::assertSame('Europe/Zurich', $events[0]['start']->getTimezone()->getName());
        self::assertSame('2026-07-12 10:00', $events[0]['start']->format('Y-m-d H:i'));
    }

    #[Test]
    public function missingPlaceIsCreatedFromApiResponse(): void
    {
        $this->writeCache('events_1_10', [[
            'data' => ['events' => ['items' => [$this->apiEvent(10, 'Messe', '2026-07-12T08:00:00Z', 7)]]],
        ]]);
        $this->writeCache('place_7', [['data' => ['place' => $this->apiPlace(7)]]]);

        $events = $this->get(TheodiaOrg::class)->getEventsByCalendars([1], 10);

        self::assertSame('Église Saint-Pierre', $events[0]['place']['name']);
        $row = $this->getConnectionPool()
            ->getConnectionForTable('tx_theodia_place')
            ->select(['*'], 'tx_theodia_place', ['place_id' => 7])
            ->fetchAssociative();
        self::assertIsArray($row);
        self::assertSame('Église Saint-Pierre', $row['name']);
        self::assertSame('XIII', $row['century']);
        self::assertSame(1250, (int)$row['year']);
        self::assertSame('CH', $row['country']);
    }

    #[Test]
    public function existingPlaceIsReusedWithoutCallingTheApi(): void
    {
        $this->getConnectionPool()->getConnectionForTable('tx_theodia_place')->insert('tx_theodia_place', [
            'pid' => 0,
            'place_id' => 6,
            'name' => 'Customized name',
        ]);
        $this->writeCache('events_1_10', [[
            'data' => ['events' => ['items' => [$this->apiEvent(10, 'Messe', '2026-07-12T08:00:00Z', 6)]]],
        ]]);

        // The service remembers places already resolved in the current process: each test uses its own place id.
        // No cache for the place: a lookup in the API would fail
        $events = $this->get(TheodiaOrg::class)->getEventsByCalendars([1], 10);

        self::assertSame('Customized name', $events[0]['place']['name']);
    }

    private function writeCache(string $key, array $data): void
    {
        file_put_contents($this->transientDirectory . 'theodia_' . $key . '.json', json_encode($data));
    }

    private function apiEvent(int $id, string $name, string $start, int $placeId = 5): array
    {
        return [
            'id' => (string)$id,
            'name' => $name,
            'isAllDay' => false,
            'start' => $start,
            'end' => null,
            'calendar' => [
                'id' => '1',
                'language' => 'fr',
                'rite' => ['id' => '2', 'name' => 'Ordinaire'],
                'place' => ['id' => (string)$placeId, 'name' => 'Église Saint-Pierre', 'latitude' => 46.2, 'longitude' => 6.1],
            ],
        ];
    }

    private function apiPlace(int $id = 5): array
    {
        return [
            'id' => (string)$id,
            'name' => 'Église Saint-Pierre',
            'street' => 'Rue de l\'Église 1',
            'postcode' => '1204',
            'locality' => 'Genève',
            'area' => 'GE',
            'latitude' => 46.2,
            'longitude' => 6.1,
            'description' => '',
            'seats' => 300,
            'url' => '',
            'patron' => 'Saint Pierre',
            'year' => 1250,
            'country' => ['id' => '1', 'code' => 'CH', 'name' => 'Suisse'],
        ];
    }
}
