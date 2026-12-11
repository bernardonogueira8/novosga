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

use App\Entity\Cliente;
use App\Entity\Prioridade;
use App\Module\DetailedScheduling\Dto\PacienteLookupResult;
use App\Module\DetailedScheduling\Service\PacienteLookupProviderInterface;
use App\Module\DetailedScheduling\Service\PacienteService;
use App\Repository\ClienteRepository;
use App\Repository\PrioridadeRepository;
use App\Service\CpfNormalizer;
use App\Service\PhoneNormalizer;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * PacienteServiceTest
 */
final class PacienteServiceTest extends TestCase
{
    public function testSuggestsStatutoryPrioritiesByAge(): void
    {
        $normal = (new Prioridade())->setId(1)->setNome('Normal')->setPeso(0);
        $idoso = (new Prioridade())->setId(2)->setNome('Idoso 60+')->setPeso(1);
        $super = (new Prioridade())->setId(3)->setNome('Superprioridade 80+')->setPeso(2);
        $prioridades = [$normal, $idoso, $super];

        $service = $this->makeService(clockDate: '2026-12-11 12:00:00');

        $this->assertSame(1, $service->suggestPriority(new DateTimeImmutable('1990-01-01'), $prioridades)?->getId());
        $this->assertSame(2, $service->suggestPriority(new DateTimeImmutable('1960-05-10'), $prioridades)?->getId());
        $this->assertSame(3, $service->suggestPriority(new DateTimeImmutable('1940-03-15'), $prioridades)?->getId());
    }

    public function testLookupByCpfPrefersLocalAndFallsBackToExternal(): void
    {
        $normal = (new Prioridade())->setId(1)->setNome('Normal')->setPeso(0);
        $idoso = (new Prioridade())->setId(2)->setNome('Idoso 60+')->setPeso(1);

        $localCliente = (new Cliente())
            ->setId(42)
            ->setNome('João Local')
            ->setDocumento('52998224725')
            ->setDataNascimento(new DateTimeImmutable('1990-01-01'))
            ->setTelefone('71999998888');

        $clienteRepo = $this->createStub(ClienteRepository::class);
        $clienteRepo->method('findOneByCpf')
            ->willReturnMap([
                ['52998224725', $localCliente],
                ['11144477735', null],
            ]);

        $prioridadeRepo = $this->createStub(PrioridadeRepository::class);
        $prioridadeRepo->method('findAtivas')->willReturn([$normal, $idoso]);

        $externalProvider = $this->createMock(PacienteLookupProviderInterface::class);
        $externalProvider->method('isConfigured')->willReturn(true);
        $externalProvider->expects($this->once())
            ->method('findByCpf')
            ->with('11144477735')
            ->willReturn(new PacienteLookupResult(
                cpf: '11144477735',
                nome: 'Cláudia Externa',
                dataNascimento: '1958-02-20',
                telefone: '71988887777',
            ));

        $service = new PacienteService(
            $this->createStub(EntityManagerInterface::class),
            $clienteRepo,
            $prioridadeRepo,
            new CpfNormalizer(),
            new PhoneNormalizer(),
            $externalProvider,
            new MockClock('2026-12-11 12:00:00'),
        );

        $localResult = $service->lookupByCpf('529.982.247-25');
        $this->assertTrue($localResult['found']);
        $this->assertSame('local', $localResult['source']);
        $this->assertSame(42, $localResult['paciente']['id']);

        $externalResult = $service->lookupByCpf('111.444.777-35');
        $this->assertTrue($externalResult['found']);
        $this->assertSame('external_api', $externalResult['source']);
        $this->assertNull($externalResult['paciente']['id']);
        $this->assertSame('Cláudia Externa', $externalResult['paciente']['nome']);
        $this->assertSame(2, $externalResult['paciente']['suggestedPriorityId']);
    }

    public function testLookupByInvalidCpfThrows(): void
    {
        $service = $this->makeService();

        $this->expectException(InvalidArgumentException::class);
        $service->lookupByCpf('111.111.111-11');
    }

    private function makeService(string $clockDate = '2026-12-11 12:00:00'): PacienteService
    {
        return new PacienteService(
            $this->createStub(EntityManagerInterface::class),
            $this->createStub(ClienteRepository::class),
            $this->createStub(PrioridadeRepository::class),
            new CpfNormalizer(),
            new PhoneNormalizer(),
            $this->createStub(PacienteLookupProviderInterface::class),
            new MockClock($clockDate),
        );
    }
}
