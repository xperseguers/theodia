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
 * LICENSE.txt file that was distributed with this source code.
 *
 * The TYPO3 project - inspiring people to share!
 */

namespace Causal\Theodia\Service;

use Causal\Theodia\Event\AfterEventsFetchedEvent;
use Psr\EventDispatcher\EventDispatcherInterface;
use TYPO3\CMS\Core\Core\Environment;
use TYPO3\CMS\Core\Database\ConnectionPool;
use TYPO3\CMS\Core\Exception\SiteNotFoundException;
use TYPO3\CMS\Core\Log\LogManager;
use TYPO3\CMS\Core\Site\Entity\Site;
use TYPO3\CMS\Core\Site\SiteFinder;
use TYPO3\CMS\Core\Utility\GeneralUtility;

class TheodiaOrg
{
    public function __construct(
        private readonly EventDispatcherInterface $eventDispatcher
    ) {}

    /**
     * Returns the last API problem detected while contacting THEODIA, if any.
     *
     * @return array{problem: string, detail: string, time: int}|null
     */
    public static function getApiProblem(): ?array
    {
        $fileName = self::getApiProblemFileName();
        if (!is_file($fileName)) {
            return null;
        }
        $data = json_decode((string)file_get_contents($fileName), true);
        if (!is_array($data) || !isset($data['problem'], $data['time'])) {
            return null;
        }

        return [
            'problem' => (string)$data['problem'],
            'detail' => (string)($data['detail'] ?? ''),
            'time' => (int)$data['time'],
        ];
    }

    private static function getApiProblemFileName(): string
    {
        return Environment::getVarPath() . '/transient/theodia_api_problem.json';
    }

    private function recordApiProblem(?string $problem, string $detail = ''): void
    {
        if ($problem === null) {
            if (is_file(self::getApiProblemFileName())) {
                @unlink(self::getApiProblemFileName());
            }
            return;
        }
        GeneralUtility::writeFile(
            self::getApiProblemFileName(),
            (string)json_encode(['problem' => $problem, 'detail' => $detail, 'time' => time()])
        );
    }

    /**
     * @return array<int, string>
     */
    public static function getTheodiaCalendars(int $storage): array
    {
        $calendars = [];

        try {
            $site = GeneralUtility::makeInstance(SiteFinder::class)->getSiteByPageId($storage);
        } catch (SiteNotFoundException $e) {
            return $calendars;
        }

        $theodiaCalendars = $site->getConfiguration()['tx_theodia_calendars'] ?? [];
        foreach ($theodiaCalendars as $theodiaCalendar) {
            $id = (int)$theodiaCalendar['id'];
            $calendars[$id] = trim($theodiaCalendar['name']);
        }

        // Sort calendars
        asort($calendars);

        return $calendars;
    }

    /**
     * @param int[] $calendars
     * @return list<array<string, mixed>>
     * @throws \DateMalformedStringException
     * @throws \RuntimeException if THEODIA cannot be reached with a valid configuration
     */
    public function getEventsByCalendars(array $calendars, int $items = 10, int $cacheLifeTime = 14400): array
    {
        if (empty($calendars)) {
            return [];
        }

        /** @var Site $site */
        $site = $GLOBALS['TYPO3_REQUEST']->getAttribute('site');

        $today = date('Y-m-d');
        sort($calendars);
        $payload = $this->prepareEventsPayload($calendars, $today, $items);
        $cacheKey = 'events_' . implode('-', $calendars) . '_' . $items;
        $data = $this->callApi($site, $payload, $cacheKey, $cacheLifeTime - 10 /* safeguard */);

        $events = $data[0]['data']['events']['items'] ?? [];
        foreach ($events as &$event) {
            if (!($event['cancelled'] ?? false)) {
                // Possibly not semantically "cancelled"
                $event['cancelled'] = preg_match('/annul[ée]/i', $event['name']);
            }
            $event['name'] = mb_eregi_replace('\\s*-?\\s*\\(?annul.e?\\)?\\s*-?\\s*', '', $event['name']);
            foreach (['start', 'end'] as $dateKey) {
                if (!empty($event[$dateKey])) {
                    $date = new \DateTime($event[$dateKey]);
                    $date->setTimezone(new \DateTimeZone('Europe/Zurich'));
                    $event[$dateKey] = $date;
                }
            }

            // Extend with the place of this event
            $placeId = (int)$event['calendar']['place']['id'];
            $event['place'] = $this->getPlace($site, $placeId);

            // Clean-up some types
            $event['id'] = (int)$event['id'];
            $event['cancelled'] = (bool)$event['cancelled'];
            $event['calendar']['id'] = (int)$event['calendar']['id'];
            $event['calendar']['place']['id'] = (int)$event['calendar']['place']['id'];
            $event['calendar']['rite']['id'] = (int)$event['calendar']['rite']['id'];
        }

        $afterEventsFetchedEvent = new AfterEventsFetchedEvent($calendars, $events);
        $this->eventDispatcher->dispatch($afterEventsFetchedEvent);

        return $afterEventsFetchedEvent->getEvents();
    }

    /**
     * @return array<string, mixed>
     */
    protected function getPlace(Site $site, int $id): array
    {
        static $places = [];

        if (!isset($places[$id])) {
            $places[$id] = $this->createAndFetchTheodiaPlace($site, $id);
        }

        return $places[$id];
    }

    /**
     * @param list<array<string, mixed>> $payload
     * @return list<array<string, mixed>>
     */
    protected function callApi(Site $site, array $payload, string $cacheKey, int $cacheLifeTime): array
    {
        $data = [];
        $cacheDirectory = Environment::getVarPath() . '/transient/';
        $cacheFileName = $cacheDirectory . 'theodia_' . $cacheKey . '.json';
        $useCache = file_exists($cacheFileName);

        if (!$useCache || $cacheLifeTime < $GLOBALS['EXEC_TIME'] - filemtime($cacheFileName)) {
            $payload = json_encode($payload);

            // Try to or must fetch fresh content
            $url = 'https://theodia.org/graphql?language=fr';
            $headers = [
                'accept: application/json',
                'content-type: application/json',
                $this->sign($site, $payload),
            ];

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_HEADER, false);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_FRESH_CONNECT, true);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
            $cloudflareChallenge = false;
            curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($curl, string $header) use (&$cloudflareChallenge): int {
                if (preg_match('/^cf-mitigated:\s*challenge/i', $header)) {
                    $cloudflareChallenge = true;
                }
                return strlen($header);
            });

            $content = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            unset($ch);

            if ($httpCode === 200 && $content) {
                $data = json_decode($content, true) ?? [];
                if ($data && !isset($data['error'])) {
                    GeneralUtility::writeFile($cacheFileName, $content);
                    $this->recordApiProblem(null);
                } else {
                    $useCache = file_exists($cacheFileName);
                }
            } elseif (in_array($httpCode, [400, 401, 403], true)) {
                // THEODIA answers with 400 on a wrong signature (key or time), 403 may come from Cloudflare
                $this->recordApiProblem(
                    $cloudflareChallenge ? 'cloudflare' : 'invalid_key',
                    $cloudflareChallenge ? '' : $this->describeApiKey($site)
                );
                if ($useCache) {
                    // Do not break the website when stale data is available
                    GeneralUtility::makeInstance(LogManager::class)->getLogger(__CLASS__)->warning(
                        'THEODIA returned HTTP ' . $httpCode . ($cloudflareChallenge ? ' (Cloudflare challenge)' : '') . ', using stale cache',
                        ['cacheFile' => $cacheFileName]
                    );
                } elseif ($cloudflareChallenge) {
                    throw new \RuntimeException(
                        sprintf(
                            'THEODIA is challenging this server with Cloudflare (HTTP %d, cf-mitigated: challenge), the request did not reach the API. Ask THEODIA to allowlist the IP address of this server (server time: %s)',
                            $httpCode,
                            gmdate('Y-m-d\\TH:i:s\\Z')
                        ),
                        1765799105
                    );
                } else {
                    throw new \RuntimeException(
                        sprintf(
                            "Your THEODIA API key is invalid, or your server's time is not synchronized (%s, server time: %s)",
                            $this->describeApiKey($site),
                            gmdate('Y-m-d\\TH:i:s\\Z')
                        ),
                        1758789409
                    );
                }
            } else {
                $this->recordApiProblem('unavailable', 'HTTP ' . $httpCode);
                $useCache = file_exists($cacheFileName);
            }
        }

        if ($useCache) {
            $content = file_get_contents($cacheFileName);
            $data = json_decode($content, true) ?? [];
        }

        return $data;
    }

    /**
     * @param int[] $calendars
     * @return array<int, array<string, mixed>>
     * @throws \Random\RandomException
     */
    protected function prepareEventsPayload(array $calendars, string $dateYmd, int $itemsPerPage = 10): array
    {
        // Trick theodia into not detecting our fetch of information too easily
        // by asking future events with a time anytime between midnight and 07:59:59
        $hour = random_int(0, 7);
        $minute = random_int(0, 59);
        $second = random_int(0, 59);
        $startDate = $dateYmd . 'T' . sprintf('%02d:%02d:%02d', $hour, $minute, $second) . 'Z';

        $parameters = [[
            'operationName' => 'Events',
            'variables' => [
                'pagination' => [
                    'pageIndex' => 0,
                    'pageSize' => $itemsPerPage,
                    'offset' => null,
                ],
                'filter' => [
                    'groups' => [[
                        'joins' => [
                            'calendar' => [
                                'joins' => [
                                    //'rite' => [],
                                    'place' => [
                                        'type' => 'innerJoin',
                                        'joins' => [
                                            'country' => [
                                                'type' => 'leftJoin',
                                            ],
                                        ],
                                    ],
                                ],
                                'type' => 'innerJoin',
                            ],
                        ],
                        'conditions' => [
                            [
                                'isExcluded' => [
                                    'equal' => [
                                        'value' => false,
                                    ],
                                ],
                            ],
                            [
                                'start' => [
                                    'greaterOrEqual' => [
                                        'value' => $startDate,
                                    ],
                                ],
                            ],
                            [
                                'calendar' => [
                                    'in' => [
                                        'values' => $calendars,
                                    ],
                                ],
                            ],
                        ],
                    ]],
                ],
                'sorting' => [[
                    'field' => 'start',
                    'order' => 'ASC',
                ]],
            ],
            'query' => 'query Events($filter: EventFilter, $sorting: [EventSorting!], $pagination: PaginationInput) {
                  events(filter: $filter, sorting: $sorting, pagination: $pagination) {
                    items {
                      id
                      name
                      isAllDay
                      start
                      end
                      calendar {
                        id
                        language
                        rite {
                          id
                          name
                        }
                        place {
                          id
                          name
                          latitude
                          longitude
                        }
                      }
                    }
                    pageSize
                    pageIndex
                    length
                  }
                }
            ',
        ]];

        return $parameters;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function prepareFrontOfficePlacePayload(int $placeId): array
    {
        $parameters = [[
            'operationName' => 'FrontOfficePlace',
            'variables' => [
                'id' => $placeId,
            ],
            'query' => 'query FrontOfficePlace($id: PlaceID!) {
                  place(id: $id) {
                    ...FrontOfficePlaceFields
                    __typename
                  }
                }

                fragment FrontOfficePlaceFields on Place {
                  id
                  name
                  street
                  postcode
                  locality
                  area
                  latitude
                  longitude
                  description
                  seats
                  url
                  patron
                  year
                  country {
                    id
                    code
                    name
                  }
                  type {
                    id
                    name
                  }
                  images {
                    id
                    source
                  }
                }
            ',
        ]];

        return $parameters;
    }

    /**
     * @param Site $site
     * @param int $id
     * @return array<string, mixed>
     */
    protected function createAndFetchTheodiaPlace(Site $site, int $id): array
    {
        $storage = (int)($site->getConfiguration()['tx_theodia_storage'] ?? 0);
        $freeStorage = (bool)($site->getConfiguration()['tx_theodia_free_storage'] ?? false);

        $tableConnection = GeneralUtility::makeInstance(ConnectionPool::class)
            ->getConnectionForTable('tx_theodia_place');

        $where = [
            'place_id' => $id,
        ];
        if (!empty($storage) && !$freeStorage) {
            $where['pid'] = $storage;
        }

        if (!$freeStorage) {
            $data = $tableConnection
                ->select(
                    ['*'],
                    'tx_theodia_place',
                    $where
                )
                ->fetchAssociative();

            if (!empty($data)) {
                // Place already exists in database, we do not update it
                return $data;
            }
        } else {
            // We need to fetch all possible places in the TYPO3 install and figure
            // out which one is the right one for the corresponding site
            $places = $tableConnection
                ->select(
                    ['*'],
                    'tx_theodia_place',
                    $where
                )
                ->fetchAllAssociative();
            if (!empty($places)) {
                // We first try to find the place in the default storage of the site
                foreach ($places as $place) {
                    if ($place['pid'] === $storage) {
                        return $place;
                    }
                }
                // We then try to find the place in any storage of the site
                $siteFinder = GeneralUtility::makeInstance(SiteFinder::class);
                foreach ($places as $place) {
                    $placeSite = $siteFinder->getSiteByPageId($place['pid']);
                    if ($placeSite === $site) {
                        return $place;
                    }
                }
                // Finally, we just return the first place, in any site, we found
                // TODO: possible enhancement? check if $place['pid'] is "within"
                // the site's storage, from the point of view of the whole rootline,
                // thus even outside of the corresponding site's boundary to support
                // multi-site installations where a site is "within" another site
                // and if not, skip that place (that would be two completely separate
                // sites without anything in common)
                return $places[0];
            }
        }

        $payload = $this->prepareFrontOfficePlacePayload($id);
        $info = $this->callApi($site, $payload, 'place_' . $id, 604800 /* 1 week */);
        // TODO: (possibly) extract image from THEODIA by fetching $info['_links']['images']['href']

        $place = $info[0]['data']['place'];
        $data = [
            'pid' => $storage,
            'tstamp' => $GLOBALS['EXEC_TIME'],
            'crdate' => $GLOBALS['EXEC_TIME'],
            'place_id' => $id,
            'name' => $place['name'],
            'latitude' => $place['latitude'],
            'longitude' => $place['longitude'],
            'patron' => $place['patron'],
            'description' => $place['description'],
            'year' => (int)$place['year'],
            'seats' => (int)($place['seats'] ?? 0),
            'address' => $place['street'],
            'postal_code' => $place['postcode'],
            'city' => $place['locality'],
            'region' => $place['area'],
            'country' => $place['country']['code'] ?? 'CH',
            'url' => $place['url'] ?? '',
        ];
        if ($data['year'] > 0) {
            $data['century'] = $this->numberToRomanRepresentation(intdiv($data['year'], 100) + 1);
        }

        $tableConnection->insert('tx_theodia_place', $data);

        return $tableConnection
            ->select(
                ['*'],
                'tx_theodia_place',
                $where
            )
            ->fetchAssociative();
    }

    /**
     * @param int $number
     * @return string
     */
    private function numberToRomanRepresentation(int $number): string
    {
        $map = [
            'M' => 1000,
            'CM' => 900,
            'D' => 500,
            'CD' => 400,
            'C' => 100,
            'XC' => 90,
            'L' => 50,
            'XL' => 40,
            'X' => 10,
            'IX' => 9,
            'V' => 5,
            'IV' => 4,
            'I' => 1,
        ];
        $returnValue = '';
        while ($number > 0) {
            foreach ($map as $roman => $int) {
                if ($number >= $int) {
                    $number -= $int;
                    $returnValue .= $roman;
                    break;
                }
            }
        }
        return $returnValue;
    }

    /**
     * Returns the HTTP header to sign the GraphQL query with the configured key
     */
    /**
     * Returns a masked description of the configured API key, safe to be logged.
     */
    private function describeApiKey(Site $site): string
    {
        $key = (string)($site->getConfiguration()['tx_theodia_api_key'] ?? '');
        $length = strlen($key);
        if ($length === 0) {
            return 'key: none';
        }
        $masked = $length > 8
            ? substr($key, 0, 4) . '…' . substr($key, -4)
            : str_repeat('*', $length);

        return sprintf('key: %s, %d chars', $masked, $length);
    }

    private function sign(Site $site, string $payload): string
    {
        $key = $site->getConfiguration()['tx_theodia_api_key'] ?? null;
        if (!$key) {
            throw new \RuntimeException('You must configure a THEODIA API key. Get your API key via https://about.theodia.org/api', 1758789702);
        }

        $timestamp = time();
        $hashPayload = $timestamp . $payload;
        $hash = hash_hmac('sha256', $hashPayload, $key);

        return "X-Signature: v1.$timestamp.$hash";
    }
}
