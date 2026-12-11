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

namespace App\Tests\Service;

use App\Service\CpfNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * CpfNormalizerTest
 */
final class CpfNormalizerTest extends TestCase
{
    private CpfNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new CpfNormalizer();
    }

    public function testValidCpfs(): void
    {
        $this->assertTrue($this->normalizer->isValid('52998224725'));
        $this->assertTrue($this->normalizer->isValid('529.982.247-25'));
        $this->assertTrue($this->normalizer->isValid('11144477735'));
    }

    public function testInvalidCpfs(): void
    {
        $this->assertFalse($this->normalizer->isValid('11111111111'));
        $this->assertFalse($this->normalizer->isValid('000.000.000-00'));
        $this->assertFalse($this->normalizer->isValid('52998224720'));
        $this->assertFalse($this->normalizer->isValid('123456'));
        $this->assertFalse($this->normalizer->isValid(''));
    }

    public function testDigitsOnlyAndFormat(): void
    {
        $this->assertSame('52998224725', $this->normalizer->digitsOnly('529.982.247-25'));
        $this->assertSame('529.982.247-25', $this->normalizer->format('52998224725'));
        $this->assertSame('12345', $this->normalizer->format(' 12345 '));
    }
}
