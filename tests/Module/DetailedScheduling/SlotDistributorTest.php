<?php

declare(strict_types=1);

/*
 * This file is part of the NovoSGA project.
 *
 * (c) Rogerio Lino <rogeriolino@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Tests\Module\DetailedScheduling;

use App\Module\DetailedScheduling\Service\SlotDistributor;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SlotDistributorTest extends TestCase
{
    public function testExactDivisionGeneratesQuarterHours(): void
    {
        $blocks = (new SlotDistributor())->distribute(8, 12, 16);

        $this->assertCount(4, $blocks);
        $this->assertSame(['08:00', '08:15', '08:30', '08:45'], $blocks[0]['times']);
        $this->assertSame('11:00 – 12:00', $blocks[3]['label']);
        $this->assertSame(16, array_sum(array_column($blocks, 'count')));
    }

    public function testRemainderGoesToFirstHours(): void
    {
        $blocks = (new SlotDistributor())->distribute(8, 12, 10);

        $this->assertSame([3, 3, 2, 2], array_column($blocks, 'count'));
        $this->assertSame(['08:00', '08:20', '08:40'], $blocks[0]['times']);
        $this->assertSame(['10:00', '10:30'], $blocks[2]['times']);
    }

    public function testFewerSlotsThanHoursLeavesEmptyBlocks(): void
    {
        $blocks = (new SlotDistributor())->distribute(8, 12, 2);

        $this->assertSame([1, 1, 0, 0], array_column($blocks, 'count'));
        $this->assertSame([], $blocks[3]['times']);
    }

    public function testContinuousShiftWithoutBreak(): void
    {
        $blocks = (new SlotDistributor())->distribute(8, 17, 36);

        $this->assertCount(9, $blocks);
        $this->assertSame(36, array_sum(array_column($blocks, 'count')));
    }

    public function testInvalidInputIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new SlotDistributor())->distribute(12, 8, 10);
    }

    public function testTooManySlotsPerHourIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new SlotDistributor())->distribute(8, 9, 61);
    }
}
