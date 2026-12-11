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

use App\Entity\Metadata;
use App\Module\DetailedScheduling\Service\HttpPacienteLookupProvider;
use App\Service\CpfNormalizer;
use App\Service\ExtraModulesSettingsService;
use App\Service\PhoneNormalizer;
use Novosga\Repository\MetadataRepositoryInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Serializer\Normalizer\ObjectNormalizer;

/**
 * HttpPacienteLookupProviderTest
 */
final class HttpPacienteLookupProviderTest extends TestCase
{
    public function testReturnsNullWhenDisabled(): void
    {
        $settingsService = $this->makeSettingsService([
            'cpfLookupEnabled' => false,
            'cpfLookupUrl' => 'https://api.example.com/pacientes/{cpf}',
        ]);

        $provider = new HttpPacienteLookupProvider(
            new MockHttpClient(),
            $settingsService,
            new CpfNormalizer(),
            new PhoneNormalizer(),
            new NullLogger(),
        );

        $this->assertFalse($provider->isConfigured());
        $this->assertNull($provider->findByCpf('52998224725'));
    }

    public function testMapsExternalApiResponse(): void
    {
        $settingsService = $this->makeSettingsService([
            'cpfLookupEnabled' => true,
            'cpfLookupUrl' => 'https://api.example.com/pacientes/{cpf}',
            'cpfLookupAuthHeader' => 'X-Api-Key',
            'cpfLookupAuthToken' => 'secret-token',
            'cpfLookupTimeoutSeconds' => 3,
        ]);

        $capturedUrl = null;
        $capturedHeaders = [];

        $httpClient = new MockHttpClient(function (
            string $method,
            string $url,
            array $options,
        ) use (
            &$capturedUrl,
            &$capturedHeaders,
        ): MockResponse {
            $capturedUrl = $url;
            $capturedHeaders = $options['normalized_headers'] ?? [];

            return new MockResponse(json_encode([
                'data' => [
                    'nome' => 'Maria Aparecida Silva',
                    'data_nascimento' => '1958-04-12',
                    'celular' => '+55 (71) 99988-7766',
                    'prontuario' => 'CIMEB-001',
                ],
            ], JSON_THROW_ON_ERROR));
        });

        $provider = new HttpPacienteLookupProvider(
            $httpClient,
            $settingsService,
            new CpfNormalizer(),
            new PhoneNormalizer(),
            new NullLogger(),
        );

        $result = $provider->findByCpf('529.982.247-25');

        $this->assertNotNull($result);
        $this->assertSame('https://api.example.com/pacientes/52998224725', $capturedUrl);
        $this->assertArrayHasKey('x-api-key', $capturedHeaders);
        $this->assertSame('52998224725', $result->cpf);
        $this->assertSame('Maria Aparecida Silva', $result->nome);
        $this->assertSame('1958-04-12', $result->dataNascimento);
        $this->assertSame('71999887766', $result->telefone);
        $this->assertSame(['prontuario' => 'CIMEB-001'], $result->extras);
    }

    public function testHandles404AndServerErrorsGracefully(): void
    {
        $settingsService = $this->makeSettingsService([
            'cpfLookupEnabled' => true,
            'cpfLookupUrl' => 'https://api.example.com/pacientes/{cpf}',
        ]);

        $httpClient = new MockHttpClient([
            new MockResponse('', ['http_code' => 404]),
            new MockResponse('Internal Error', ['http_code' => 500]),
        ]);

        $provider = new HttpPacienteLookupProvider(
            $httpClient,
            $settingsService,
            new CpfNormalizer(),
            new PhoneNormalizer(),
            new NullLogger(),
        );

        $this->assertNull($provider->findByCpf('52998224725'));
        $this->assertNull($provider->findByCpf('52998224725'));
    }

    /** @param array<string,mixed> $values */
    private function makeSettingsService(array $values): ExtraModulesSettingsService
    {
        $meta = (new Metadata())->setValue($values);
        $repo = $this->createStub(MetadataRepositoryInterface::class);
        $repo->method('findOneBy')->willReturn($meta);

        $normalizer = new ObjectNormalizer();

        return new ExtraModulesSettingsService($normalizer, $normalizer, $repo);
    }
}
