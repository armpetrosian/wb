<?php

namespace App\Services;

use App\Models\Account;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\ResponseInterface;

class WbApiClient
{
    protected Client $http;
    protected string $baseUrl;
    protected string $apiKey;
    protected ?Account $account = null;

    /** Максимум попыток на один запрос (первая + повторы) */
    protected int $maxAttempts;
    protected int $initialDelay = 1;
    protected int $pageLimit;
    protected bool $debug;
    protected bool $echo;

    public function __construct(?Account $account = null, ?string $apiKey = null, ?Client $http = null)
    {
        $config = config('services.wildberries', []);

        $this->debug = (bool) config('app.debug', false);
        $this->echo = app()->runningInConsole() && !app()->runningUnitTests();
        $this->maxAttempts = max(1, (int) ($config['max_attempts'] ?? 6));
        $this->pageLimit = max(1, (int) ($config['page_limit'] ?? 500));
        $this->account = $account;

        $this->baseUrl = rtrim($account?->apiService?->base_url ?: ($config['host'] ?? ''), '/') . '/';

        if ($apiKey !== null) {
            $this->apiKey = $apiKey;
        } elseif ($account?->activeToken) {
            $this->apiKey = $account->activeToken->token_value;
        } else {
            $this->apiKey = (string) ($config['key'] ?? '');
            if ($account) {
                $this->logWarning("Аккаунт {$account->id} ({$account->name}) не имеет активного токена. Используется WB_API_KEY из .env.");
            }
        }

        $this->http = $http ?? new Client([
            'base_uri' => $this->baseUrl,
            'timeout' => (int) ($config['timeout'] ?? 30),
            'http_errors' => false,
        ]);
    }

    public function getAccount(): ?Account
    {
        return $this->account;
    }

    /**
     * Выгружает все страницы эндпоинта. При неустранимой ошибке бросает исключение
     * (а не возвращает «молча» неполные данные).
     */
    public function getPaginated(string $endpoint, array $params = [], ?int $limit = null): array
    {
        $limit = $limit ?? $this->pageLimit;

        if ($endpoint === 'stocks') {
            // Остатки API отдаёт только на текущий день
            $params['dateFrom'] = now()->toDateString();
            unset($params['dateTo']);
        }

        $this->logDebug('Начало выгрузки данных', ['endpoint' => $endpoint, 'params' => $params]);

        $allData = [];
        $page = 1;

        while (true) {
            $body = $this->request($endpoint, array_merge($params, [
                'page' => $page,
                'limit' => $limit,
            ]), $page);

            $data = $body['data'] ?? [];
            if (!is_array($data)) {
                throw new \RuntimeException("Некорректный формат ответа API для {$endpoint}: поле data не является массивом");
            }
            array_push($allData, ...array_values($data));

            $this->logDebug('Данные получены', [
                'endpoint' => $endpoint,
                'page' => $page,
                'items' => count($data),
                'total' => count($allData),
            ]);

            $lastPage = $body['meta']['last_page'] ?? null;
            $isLast = $lastPage !== null ? $page >= (int) $lastPage : count($data) < $limit;

            if ($isLast || count($data) === 0) {
                break;
            }

            $page++;
        }

        $this->logInfo('Выгрузка данных завершена', [
            'endpoint' => $endpoint,
            'pages' => $page,
            'items' => count($allData),
            'account_id' => $this->account?->id,
        ]);

        return $allData;
    }

    public function getSales(string $dateFrom, string $dateTo, array $params = []): array
    {
        return $this->getPaginated('sales', array_merge($params, compact('dateFrom', 'dateTo')));
    }

    public function getOrders(string $dateFrom, string $dateTo, array $params = []): array
    {
        return $this->getPaginated('orders', array_merge($params, compact('dateFrom', 'dateTo')));
    }

    public function getStocks(array $params = []): array
    {
        return $this->getPaginated('stocks', $params);
    }

    public function getIncomes(string $dateFrom, string $dateTo, array $params = []): array
    {
        return $this->getPaginated('incomes', array_merge($params, compact('dateFrom', 'dateTo')));
    }

    /**
     * Одиночный (непостраничный) запрос.
     */
    public function get(string $endpoint, array $params = []): array
    {
        return $this->request($endpoint, $params);
    }

    public function updateToken(string $newToken): void
    {
        $this->apiKey = $newToken;
    }

    public function updateFromAccount(Account $account): void
    {
        $this->account = $account;
        $this->updateToken($account->activeToken?->token_value ?? (string) config('services.wildberries.key', ''));
    }

    /**
     * Запрос с повторами: повторяются только сетевые ошибки, 429 и 5xx.
     * Остальные 4xx (неверный токен, неверные параметры) повторять бессмысленно.
     */
    protected function request(string $endpoint, array $query, int $page = 1): array
    {
        $query['key'] = $this->apiKey;

        for ($attempt = 1; $attempt <= $this->maxAttempts; $attempt++) {
            $retryAfter = null;

            try {
                $start = microtime(true);
                $response = $this->http->request('GET', "api/{$endpoint}", [
                    'query' => $query,
                    'headers' => [
                        'Authorization' => 'Bearer ' . $this->apiKey,
                        'Accept' => 'application/json',
                    ],
                ]);
                $duration = round((microtime(true) - $start) * 1000);
                $status = $response->getStatusCode();

                $this->logRequest($endpoint, $status, $duration, $attempt, $page);

                if ($status === 200) {
                    $body = json_decode((string) $response->getBody(), true);
                    if (!is_array($body)) {
                        throw new \RuntimeException("API {$endpoint} вернул некорректный JSON");
                    }

                    return $body;
                }

                if (!$this->isRetryable($status)) {
                    throw new \RuntimeException("Ошибка API {$status} для {$endpoint}: " . $this->errorMessage($response));
                }

                $reason = "HTTP {$status}";
                $retryAfter = $this->retryAfter($response);
            } catch (GuzzleException $e) {
                // Таймауты, обрыв соединения и т.п.
                $reason = $this->redact($e->getMessage());
                $this->logError("Ошибка соединения с API {$endpoint}: {$reason}", ['attempt' => $attempt]);
            }

            if ($attempt === $this->maxAttempts) {
                break;
            }

            $wait = $retryAfter ?? $this->calculateBackoff($attempt);
            $this->logWarning("Временная ошибка ({$reason}) для {$endpoint}. Повтор через {$wait} сек. (попытка {$attempt}/{$this->maxAttempts})");
            $this->pause($wait);
        }

        throw new \RuntimeException("Запрос к API {$endpoint} не выполнен: исчерпаны все попытки ({$this->maxAttempts}). Последняя ошибка: {$reason}");
    }

    protected function isRetryable(int $status): bool
    {
        return $status === 429 || $status >= 500;
    }

    protected function retryAfter(ResponseInterface $response): ?int
    {
        $header = $response->getHeaderLine('Retry-After');

        return is_numeric($header) ? min(60, max(1, (int) $header)) : null;
    }

    protected function errorMessage(ResponseInterface $response): string
    {
        $body = json_decode((string) $response->getBody(), true);

        return is_array($body) ? (string) ($body['message'] ?? $body['error'] ?? 'Неизвестная ошибка') : 'Неизвестная ошибка';
    }

    /** Экспоненциальная задержка с джиттером: 1, 2, 4, 8... сек + до 1 сек */
    protected function calculateBackoff(int $attempt): int
    {
        $backoff = $this->initialDelay * (2 ** ($attempt - 1));

        return (int) ceil($backoff + mt_rand(0, 1000) / 1000);
    }

    /** Вынесено в отдельный метод, чтобы в тестах не ждать реально */
    protected function pause(int $seconds): void
    {
        sleep($seconds);
    }

    protected function logRequest(string $endpoint, int $status, float $durationMs, int $attempt, int $page): void
    {
        $msg = sprintf(
            'HTTP %d | %s | %dms | попытка %d | страница %d | аккаунт %s',
            $status,
            $endpoint,
            $durationMs,
            $attempt,
            $page,
            $this->account?->id ?? 'system'
        );

        match (true) {
            $status >= 400 => $this->logError($msg),
            $attempt > 1 => $this->logWarning($msg),
            default => $this->logDebug($msg),
        };
    }

    /** Токен передаётся в query (?key=...), и Guzzle включает URL в текст ошибок — маскируем его */
    protected function redact(string $text): string
    {
        return $this->apiKey !== '' ? str_replace($this->apiKey, '***', $text) : $text;
    }

    protected function line(string $level, string $message, array $context = []): void
    {
        $message = $this->redact($message);
        $context = json_decode($this->redact(json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), true) ?? [];

        Log::log($level, $message, $context);

        if (!$this->echo) {
            return;
        }

        $colors = ['debug' => "\033[34m", 'info' => "\033[32m", 'warning' => "\033[33m", 'error' => "\033[31m"];
        $label = ['debug' => 'DEBUG', 'info' => 'INFO', 'warning' => 'WARN', 'error' => 'ERROR'][$level];
        $suffix = $context ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : '';

        echo "{$colors[$level]}[{$label}] {$message}{$suffix}\033[0m\n";
    }

    protected function logDebug(string $message, array $context = []): void
    {
        if ($this->debug) {
            $this->line('debug', $message, $context);
        }
    }

    protected function logInfo(string $message, array $context = []): void
    {
        $this->line('info', $message, $context);
    }

    protected function logWarning(string $message, array $context = []): void
    {
        $this->line('warning', $message, $context);
    }

    protected function logError(string $message, array $context = []): void
    {
        $this->line('error', $message, $context);
    }
}
