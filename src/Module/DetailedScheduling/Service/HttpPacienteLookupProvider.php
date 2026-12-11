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

namespace App\Module\DetailedScheduling\Service;

use App\Module\DetailedScheduling\Dto\PacienteLookupResult;
use App\Service\CpfNormalizer;
use App\Service\ExtraModulesSettingsService;
use App\Service\PhoneNormalizer;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * HTTP client provider for external CPF patient lookup APIs.
 */
final class HttpPacienteLookupProvider implements PacienteLookupProviderInterface
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ExtraModulesSettingsService $settingsService,
        private readonly CpfNormalizer $cpfNormalizer,
        private readonly PhoneNormalizer $phoneNormalizer,
        private readonly LoggerInterface $logger,
    ) {
    }

    public function isConfigured(): bool
    {
        $settings = $this->settingsService->load();

        return $settings->cpfLookupEnabled && trim($settings->cpfLookupUrl) !== '';
    }

    public function findByCpf(string $cpfDigits): ?PacienteLookupResult
    {
        if (!$this->isConfigured()) {
            return null;
        }

        $settings = $this->settingsService->load();
        $digits = $this->cpfNormalizer->digitsOnly($cpfDigits);
        if (!$this->cpfNormalizer->isValid($digits)) {
            return null;
        }

        $urlTemplate = trim($settings->cpfLookupUrl);
        $url = str_contains($urlTemplate, '{cpf}')
            ? str_replace('{cpf}', rawurlencode($digits), $urlTemplate)
            : rtrim($urlTemplate, '/') . '/' . rawurlencode($digits);

        $headers = [
            'Accept' => 'application/json',
        ];
        if (trim($settings->cpfLookupAuthHeader) !== '' && trim($settings->cpfLookupAuthToken) !== '') {
            $headers[trim($settings->cpfLookupAuthHeader)] = trim($settings->cpfLookupAuthToken);
        }

        $timeout = max(1, min(15, $settings->cpfLookupTimeoutSeconds));

        try {
            $response = $this->httpClient->request('GET', $url, [
                'headers' => $headers,
                'timeout' => $timeout,
            ]);

            $statusCode = $response->getStatusCode();
            if ($statusCode === 404) {
                return null;
            }

            if ($statusCode < 200 || $statusCode >= 300) {
                $this->logger->warning('External CPF lookup returned non-2xx status', [
                    'status_code' => $statusCode,
                ]);

                return null;
            }

            /** @var mixed $payload */
            $payload = json_decode($response->getContent(), true);
            if (!is_array($payload)) {
                return null;
            }

            return $this->mapPayload($digits, $payload);
        } catch (Throwable $e) {
            // Never log personal data; log only operational error metadata.
            $this->logger->error('External CPF lookup request failed', [
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param array<mixed> $payload
     */
    private function mapPayload(string $cpfDigits, array $payload): ?PacienteLookupResult
    {
        /** @var array<string,mixed> $data */
        $data = is_array($payload['data'] ?? null) ? $payload['data'] : $payload;

        $nome = $this->firstNonEmptyString($data, ['nome', 'name', 'nome_completo', 'fullName']);
        if ($nome === null) {
            return null;
        }

        $birthRaw = $this->firstNonEmptyString($data, ['dataNascimento', 'data_nascimento', 'birthDate', 'birth_date']);
        $phoneRaw = $this->firstNonEmptyString($data, ['telefone', 'phone', 'celular', 'whatsapp']);
        $email = $this->firstNonEmptyString($data, ['email']);
        $genero = $this->firstNonEmptyString($data, ['genero', 'sexo', 'gender']);

        $knownKeys = [
            'cpf', 'documento', 'nome', 'name', 'nome_completo', 'fullName',
            'dataNascimento', 'data_nascimento', 'birthDate', 'birth_date',
            'telefone', 'phone', 'celular', 'whatsapp',
            'email', 'genero', 'sexo', 'gender',
        ];
        $extras = array_diff_key($data, array_flip($knownKeys));

        return new PacienteLookupResult(
            cpf: $cpfDigits,
            nome: $nome,
            dataNascimento: $birthRaw,
            telefone: $phoneRaw !== null ? $this->phoneNormalizer->normalize($phoneRaw) : null,
            email: $email,
            genero: $genero !== null ? strtoupper(substr($genero, 0, 1)) : null,
            extras: $extras,
            source: 'external_api',
        );
    }

    /**
     * @param array<string,mixed> $data
     * @param string[] $keys
     */
    private function firstNonEmptyString(array $data, array $keys): ?string
    {
        foreach ($keys as $key) {
            $value = $data[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
