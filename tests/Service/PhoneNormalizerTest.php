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

use App\Service\PhoneNormalizer;
use PHPUnit\Framework\TestCase;

/**
 * PhoneNormalizerTest
 */
final class PhoneNormalizerTest extends TestCase
{
    private PhoneNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new PhoneNormalizer();
    }

    public function testNormalizeAndWhatsAppFormat(): void
    {
        $this->assertSame('71999998888', $this->normalizer->normalize('(71) 99999-8888'));
        $this->assertSame('71999998888', $this->normalizer->normalize('+55 (71) 99999-8888'));
        $this->assertSame('5571999998888', $this->normalizer->toWhatsAppFormat('(71) 99999-8888'));
        $this->assertSame('(71) 99999-8888', $this->normalizer->format('71999998888'));
        $this->assertSame('(71) 3333-4444', $this->normalizer->format('7133334444'));
    }

    public function testValidation(): void
    {
        $this->assertTrue($this->normalizer->isValid('(71) 99999-8888'));
        $this->assertTrue($this->normalizer->isValid('7133334444'));
        $this->assertFalse($this->normalizer->isValid('12345'));
        $this->assertFalse($this->normalizer->isValid('00999998888'));
    }
}
