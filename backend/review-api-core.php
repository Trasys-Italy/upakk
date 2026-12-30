<?php
declare(strict_types=1);
/**
 * TPS Core — API bozze da approvare per gli agenti AI (Muse).
 * Chiave dedicata separata da quella analytics (sola lettura): hash lato server in
 * <privato>/review-api.json, header X-TPS-Review-Key oppure Authorization: Bearer,
 * mai in query string, rate limit e lockout sul modello analytics-api-core.php.
 * Rotte: status | draft (POST deposito) | decisions (GET esiti) | ack (POST distribuzione).
 * Vedi docs/tps/BOZZE-DA-APPROVARE.md.
 */
require_once __DIR__ . '/content/content-review.php';
require_once __DIR__ . '/analytics-api-core.php'; // solo per authorizationHeader() condivisa

final class TpsReviewApi
{
    public function __construct(
        private readonly ?PDO $db,
        private readonly string $privateDir,
        private readonly string $baseUrl,
        private readonly ?Closure $mailer = null,
    ) {}

    public static function apiKeyHeader(array $server, ?array $headers = null): string
    {
        $value = $server['HTTP_X_TPS_REVIEW_KEY'] ?? '';
        if (is_string($value) && trim($value) !== '') return trim($value);
        foreach ($headers ?? [] as $name => $v) {
            if (strtolower((string)$name) === 'x-tps-review-key' && trim((string)$v) !== '') return trim((string)$v);
        }
        return '';
    }

    private function authorized(?string $auth, ?string $apiKey): bool
    {
        $candidate = null;
        if (is_string($auth) && trim($auth) !== '') {
            if (!preg_match('/^Bearer ([A-Za-z0-9_-]{32,128})$/D', trim($auth), $m)) return false;
            $candidate = $m[1];
        }
        if (is_string($apiKey) && trim($apiKey) !== '') {
            if (!preg_match('/^[A-Za-z0-9_-]{32,128}$/D', trim($apiKey))) return false;
            if ($candidate !== null && !hash_equals($candidate, trim($apiKey))) return false;
            $candidate = trim($apiKey);
        }
        return $candidate !== null && TpsContentReview::keyValid($this->privateDir, $candidate);
    }

    private function bucket(string $kind, string $remoteAddr, int $now, int $window): string
    {
        $dir = rtrim($this->privateDir, '/') . '/review-api-rate';
        if (!is_dir($dir)) @mkdir($dir, 0700, true);
        $slot = (string)intdiv($now, $window);
        foreach (glob($dir . '/*') ?: [] as $f) {
            if (is_file($f) && filemtime($f) < $now - 3600) @unlink($f);
        }
        return $dir . '/' . $kind . '-' . $slot . '-' . substr(hash('sha256', $remoteAddr . '|' . $slot . '|' . __DIR__), 0, 24);
    }

    private function count(string $bucket): int
    {
        return is_file($bucket) ? (int)file_get_contents($bucket) : 0;
    }

    private function bump(string $bucket): int
    {
        $n = $this->count($bucket) + 1;
        file_put_contents($bucket, (string)$n, LOCK_EX);
        return $n;
    }

    private function ok(array $body): array { return ['code' => 200, 'body' => $body, 'headers' => []]; }
    private function error(int $code, string $err, string $message, array $headers = []): array
    {
        return ['code' => $code, 'body' => ['error' => ['code' => $err, 'message' => $message]], 'headers' => $headers];
    }

    /** @return array{code:int,body:array,headers:array<string,string>} */
    public function handle(string $method, array $query, ?array $json, ?string $auth, string $remoteAddr, ?int $now = null, ?string $apiKey = null): array
    {
        $now ??= time();
        if ($this->bump($this->bucket('all', $remoteAddr, $now, 60)) > 120) {
            return $this->error(429, 'rate_limited', 'troppe richieste: riprova fra un minuto', ['Retry-After' => '60']);
        }
        if (TpsContentReview::loadSettings($this->privateDir)['keys'] === []) {
            return $this->error(503, 'not_configured', 'API bozze non configurata: genera la chiave nel pannello, sezione Bozze da approvare');
        }
        $rejects = $this->bucket('reject', $remoteAddr, $now, 600);
        if ($this->count($rejects) >= 10) {
            return $this->error(429, 'rate_limited', 'troppe richieste respinte: riprova fra 10 minuti', ['Retry-After' => '600']);
        }
        if (!$this->authorized($auth, $apiKey)) {
            $this->bump($rejects);
            return $this->error(401, 'unauthorized', 'non autorizzato', ['WWW-Authenticate' => 'Bearer']);
        }
        if ($this->db === null) return $this->error(503, 'source_unavailable', 'database non disponibile');
        $route = is_string($query['route'] ?? null) ? $query['route'] : 'status';
        try {
            $review = new TpsContentReview($this->db, contentStore($this->db), $this->privateDir, $this->mailer);
            switch ($route) {
                case 'status':
                    if ($method !== 'GET') return $this->error(405, 'method_not_allowed', 'solo GET', ['Allow' => 'GET']);
                    return $this->ok(['ok' => true, 'pending' => count($review->pending()),
                        'approved_undistributed' => count($review->decisions('approved', true))]);
                case 'draft':
                    if ($method !== 'POST') return $this->error(405, 'method_not_allowed', 'solo POST', ['Allow' => 'POST']);
                    if (!is_array($json)) return $this->error(400, 'bad_request', 'corpo JSON obbligatorio');
                    $out = $review->deposit($json, $this->baseUrl);
                    return $this->ok(['ok' => true, 'decision_id' => $out['decision']['id'],
                        'status' => $out['decision']['status'], 'review_url' => $out['review_url'],
                        'public_url' => $out['public_url'] ?? null,
                        'auto_approved' => $out['auto_approved'] ?? false, 'notified' => $out['notified']]);
                case 'decisions':
                    if ($method !== 'GET') return $this->error(405, 'method_not_allowed', 'solo GET', ['Allow' => 'GET']);
                    $status = is_string($query['status'] ?? null) ? $query['status'] : null;
                    $undistributed = ($query['undistributed'] ?? '') === '1';
                    $rows = $review->decisions($status, $undistributed);
                    foreach ($rows as &$r) {
                        $r['public_url'] = rtrim($this->baseUrl, '/') . (string)$r['public_path'];
                        $r['cover_url'] = $r['cover_url'] ? rtrim($this->baseUrl, '/') . $r['cover_url'] : null;
                    }
                    return $this->ok(['ok' => true, 'decisions' => $rows]);
                case 'ack':
                    if ($method !== 'POST') return $this->error(405, 'method_not_allowed', 'solo POST', ['Allow' => 'POST']);
                    $id = (int)($json['decision_id'] ?? 0);
                    if ($id < 1) return $this->error(400, 'bad_request', 'decision_id obbligatorio');
                    $d = $review->ackDistribution($id, is_array($json) ? $json : []);
                    return $this->ok(['ok' => true, 'decision_id' => $d['id'], 'distribution_ack_at' => $d['distribution_ack_at'],
                        'distribution' => $d['distribution']]);
                default:
                    return $this->error(400, 'bad_request', 'rotta non valida');
            }
        } catch (InvalidArgumentException | DomainException $e) {
            return $this->error(422, 'invalid', $e->getMessage());
        } catch (Throwable $e) {
            error_log('TPS review API: ' . get_class($e) . ' ' . $e->getMessage());
            return $this->error(500, 'internal_error', 'errore interno');
        }
    }
}
