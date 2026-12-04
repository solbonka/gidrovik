<?php

namespace App\Services\OneC;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Клиент стандартного OData-интерфейса 1С.
 *
 * OData 1С работает поверх HTTP Basic auth:
 *   GET  {base}/Catalog_Номенклатура?$format=json&$top=100&$skip=0
 *   POST {base}/Document_ЗаказПокупателя
 *
 * Имена сущностей и полей зависят от конфигурации и задаются в config/onec.php.
 */
class OneCClient
{
    private string $baseUrl;

    private string $username;

    private string $password;

    public function __construct(
        ?string $baseUrl = null,
        ?string $username = null,
        ?string $password = null,
    ) {
        $this->baseUrl = $baseUrl ?? (string) config('onec.base_url', '');
        $this->username = $username ?? (string) config('onec.username', '');
        $this->password = $password ?? (string) config('onec.password', '');
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl !== '' && $this->username !== '' && config('onec.enabled', false);
    }

    /**
     * Список записей сущности с поддержкой $filter/$select/$top/$skip.
     *
     * @param  array<string, mixed>  $query  параметры OData ($filter, $select, ...)
     * @param  callable(int): void|null  $onPage  колбэк после каждой страницы (получено записей)
     * @return array<int, array<string, mixed>>
     */
    public function getAll(string $entity, array $query = [], int $pageSize = 200, ?callable $onPage = null): array
    {
        $items = [];
        $skip = 0;

        do {
            $params = array_merge($query, [
                '$format' => 'json',
                '$top' => $pageSize,
                '$skip' => $skip,
            ]);

            $response = $this->request()->get($this->url($entity), $params);
            $this->ensureOk($response, "GET {$entity}");

            $value = $response->json('value');

            if (! is_array($value)) {
                throw new RuntimeException("Некорректный ответ OData для {$entity}: отсутствует value");
            }

            $count = count($value);
            $items = array_merge($items, $value);
            $skip += $count;

            if ($onPage !== null) {
                $onPage(count($items));
            }
        } while ($count === $pageSize);

        return $items;
    }

    /**
     * Одна страница сущности (без автопагинации).
     *
     * @param  array<string, mixed>  $query
     * @return array{value: array<int, array<string, mixed>>, '@odata.nextLink'?: string}
     */
    public function getPage(string $entity, array $query = []): array
    {
        $params = array_merge($query, ['$format' => 'json']);

        $response = $this->request()->get($this->url($entity), $params);
        $this->ensureOk($response, "GET {$entity}");

        $json = $response->json();

        if (! is_array($json) || ! isset($json['value']) || ! is_array($json['value'])) {
            throw new RuntimeException("Некорректный ответ OData для {$entity}");
        }

        return $json;
    }

    /**
     * Создание записи (POST). Возвращает Ref_Key созданного объекта.
     *
     * @param  array<string, mixed>  $data
     */
    public function post(string $entity, array $data): string
    {
        $response = $this->request()->post($this->url($entity), $data);
        $this->ensureOk($response, "POST {$entity}");

        $guid = $response->json('Ref_Key')
            ?? $this->extractGuidFromHeader($response);

        if (! is_string($guid) || $guid === '') {
            throw new RuntimeException("1С не вернула Ref_Key для созданного {$entity}");
        }

        return $guid;
    }

    /**
     * Сырой ответ $metadata для анализа доступных сущностей.
     */
    public function metadata(): string
    {
        $response = $this->request()->get($this->url('$metadata'));
        $this->ensureOk($response, 'GET $metadata');

        return $response->body();
    }

    /**
     * Поиск записи по полю (например Ref_Key контрагента по наименованию).
     *
     * @return array<string, mixed>|null
     */
    public function findOne(string $entity, string $field, string $value): ?array
    {
        $escaped = str_replace("'", "''", $value);
        $page = $this->getPage($entity, [
            '$filter' => "{$field} eq '{$escaped}'",
            '$top' => 1,
        ]);

        return $page['value'][0] ?? null;
    }

    private function url(string $entity): string
    {
        return rtrim($this->baseUrl, '/').'/'.ltrim($entity, '/');
    }

    private function request(): PendingRequest
    {
        $request = Http::timeout((int) config('onec.timeout', 60))
            ->acceptJson()
            ->withBasicAuth($this->username, $this->password);

        // В типовых внедрениях 1С часто самоподписанный сертификат;
        // отключается через ONEC_VERIFY_SSL=true при корректном сертификате
        if (! (bool) config('onec.verify_ssl', false)) {
            $request->withoutVerifying();
        }

        return $request;
    }

    private function ensureOk(Response $response, string $context): void
    {
        if ($response->successful()) {
            return;
        }

        $body = mb_substr($response->body(), 0, 2000);

        throw new RuntimeException(
            "Ошибка 1С ({$context}): HTTP {$response->status()}. {$body}"
        );
    }

    private function extractGuidFromHeader(Response $response): ?string
    {
        // 1С может вернуть созданный объект в заголовке или теле
        $body = $response->json();

        if (is_array($body)) {
            foreach (['Ref_Key', 'ref_key', 'RefKey'] as $key) {
                if (isset($body[$key]) && is_string($body[$key])) {
                    return $body[$key];
                }
            }
        }

        return null;
    }
}
