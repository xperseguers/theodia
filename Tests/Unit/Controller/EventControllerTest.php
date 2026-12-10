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

namespace Causal\Theodia\Tests\Unit\Controller;

use Causal\Theodia\Controller\EventController;
use PHPUnit\Framework\Attributes\Test;
use TYPO3\TestingFramework\Core\Unit\UnitTestCase;

/**
 * Unit test cases for class \Causal\Theodia\Controller\EventController.
 */
class EventControllerTest extends UnitTestCase
{
    #[Test]
    public function pastEventsAreRemoved(): void
    {
        $events = [
            $this->event('past', '-2 days'),
            $this->event('future', '+2 days'),
            $this->event('ongoing', '-1 day', '+1 day'),
        ];

        $names = $this->names($this->filterEvents($events));

        self::assertSame(['future', 'ongoing'], $names);
    }

    #[Test]
    public function eventsCanBeFilteredWithDateRange(): void
    {
        $events = [
            $this->event('early', '+1 day'),
            $this->event('middle', '+10 days'),
            $this->event('late', '+30 days'),
        ];
        $settings = [
            'filter_start' => strtotime('+5 days'),
            'filter_end' => strtotime('+15 days'),
        ];

        self::assertSame(['middle'], $this->names($this->filterEvents($events, $settings)));
    }

    #[Test]
    public function eventsCanBeFilteredWithRegularExpressionOnName(): void
    {
        $events = [
            $this->event('Messe dominicale', '+1 day'),
            $this->event('Vêpres', '+2 days'),
            $this->event('Messe de semaine', '+3 days'),
        ];

        $result = $this->filterEvents($events, ['filter' => '/^Messe/']);

        self::assertSame(['Messe dominicale', 'Messe de semaine'], $this->names($result));
    }

    #[Test]
    public function eventsAreGroupedByDay(): void
    {
        $day1 = new \DateTime('2026-03-14 08:00');
        $day2 = new \DateTime('2026-03-15 18:30');
        $events = [
            ['name' => 'a', 'start' => $day1],
            ['name' => 'b', 'start' => (clone $day1)->modify('+4 hours')],
            ['name' => 'c', 'start' => $day2],
        ];
        $method = new \ReflectionMethod(EventController::class, 'groupEventsByDay');

        $grouped = $method->invoke($this->createSubject(), $events);

        self::assertSame(['2026-03-14', '2026-03-15'], array_keys($grouped));
        self::assertCount(2, $grouped['2026-03-14']['events']);
        self::assertCount(1, $grouped['2026-03-15']['events']);
        self::assertSame('2026-03-14 00:00', $grouped['2026-03-14']['date']->format('Y-m-d H:i'));
    }

    private function filterEvents(array $events, array $settings = []): array
    {
        $method = new \ReflectionMethod(EventController::class, 'filterEvents');

        return array_values($method->invoke($this->createSubject($settings), $events));
    }

    private function createSubject(array $settings = []): EventController
    {
        // The constructor needs the service, which is irrelevant for the tested methods
        $subject = (new \ReflectionClass(EventController::class))->newInstanceWithoutConstructor();
        $property = new \ReflectionProperty(EventController::class, 'settings');
        $property->setValue($subject, $settings);

        return $subject;
    }

    private function event(string $name, string $start, ?string $end = null): array
    {
        return [
            'name' => $name,
            'start' => new \DateTime($start),
            'end' => $end !== null ? new \DateTime($end) : null,
        ];
    }

    private function names(array $events): array
    {
        return array_column($events, 'name');
    }
}
