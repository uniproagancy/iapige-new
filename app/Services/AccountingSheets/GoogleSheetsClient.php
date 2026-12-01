<?php

namespace App\Services\AccountingSheets;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** REST transport for one private spreadsheet. No Drive scope, no browser session. */
final class GoogleSheetsClient
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const ROOT = 'https://sheets.googleapis.com/v4/spreadsheets/';
    private ?string $token = null;
    private int $tokenExpires = 0;

    public function __construct(private readonly string $spreadsheetId, private readonly string $credentialsPath)
    {
        if (! preg_match('/^[A-Za-z0-9_-]{15,200}$/D', $spreadsheetId)) {
            throw new RuntimeException('Invalid private spreadsheet ID.');
        }
    }

    /** @return array{sheets: array<int,array{properties:array,rows:array,notes:array,hiddenColumns:array}>} */
    public function readWorkbook(): array
    {
        $metadata = $this->get(['fields' => 'sheets(properties(sheetId,title,gridProperties))']);
        $sheets = [];
        foreach ($metadata['sheets'] ?? [] as $sheet) {
            $properties = $sheet['properties'] ?? [];
            if (! isset($properties['sheetId'], $properties['title'])) {
                throw new RuntimeException('Invalid Sheets metadata response.');
            }
            $id = (int) $properties['sheetId'];
            $sheets[$id] = ['properties' => $properties, 'rows' => [], 'notes' => [], 'hiddenColumns' => []];
            $isDecemberSummary = $id === 321055282;
            $isCancellation = $id === CancelledOrdersSheetPlanner::SHEET_ID || CancelledOrdersSheetPlanner::isArchiveTitle($properties['title']);
            if (! SheetsSyncPlanner::isManagedTitle($properties['title']) && ! $isDecemberSummary && ! $isCancellation) {
                continue;
            }
            $last = (int) ($properties['gridProperties']['rowCount'] ?? 0);
            $columns = (int) ($properties['gridProperties']['columnCount'] ?? 0);
            if ($last < ($isCancellation ? 6 : 7) || $columns < ($isCancellation ? 9 : ($isDecemberSummary ? 14 : 25)) || $last > 50000 || $columns > 128) {
                throw new RuntimeException('Managed sheet size is unsupported; review its grid before syncing.');
            }
            $title = "'".str_replace("'", "''", $properties['title'])."'";
            // Read only entered values and cell notes (to protect manual notes
            // before row cleanup), not rendered or derived values.
            // Structural deletion affects the full row, including notes or draft
            // cells beyond the ordinary data columns; never hide the trailing cells.
            $endColumn = $this->columnLabel($columns);
            $grid = $this->get(['ranges' => $title.'!A1:'.$endColumn.$last, 'includeGridData' => 'true',
                'fields' => 'sheets(properties(sheetId),data(startRow,startColumn,rowData(values(userEnteredValue,note))'.($isCancellation ? ',columnMetadata(hiddenByUser)' : '').'))']);
            $returned = $grid['sheets'][0] ?? null;
            if (! is_array($returned) || (int) ($returned['properties']['sheetId'] ?? -1) !== $id) {
                throw new RuntimeException('Managed sheet changed while being read; retry synchronization.');
            }
            foreach ($returned['data'] ?? [] as $block) {
                $baseRow = (int) ($block['startRow'] ?? 0);
                $baseCol = (int) ($block['startColumn'] ?? 0);
                foreach ($block['columnMetadata'] ?? [] as $col => $dimension) {
                    $sheets[$id]['hiddenColumns'][$baseCol + $col] = (bool) ($dimension['hiddenByUser'] ?? false);
                }
                foreach ($block['rowData'] ?? [] as $offset => $row) {
                    foreach ($row['values'] ?? [] as $col => $cell) {
                        $rowIndex = $baseRow + $offset + 1;
                        $colIndex = $baseCol + $col;
                        if (isset($cell['userEnteredValue']) && is_array($cell['userEnteredValue'])) {
                            $sheets[$id]['rows'][$rowIndex][$colIndex] = $cell['userEnteredValue'];
                        }
                        if (isset($cell['note']) && is_string($cell['note']) && $cell['note'] !== '') {
                            $sheets[$id]['notes'][$rowIndex][$colIndex] = $cell['note'];
                        }
                    }
                }
            }
        }
        if ($sheets === []) {
            throw new RuntimeException('Private spreadsheet has no sheets.');
        }

        return ['sheets' => $sheets];
    }

    private function columnLabel(int $oneBased): string
    {
        $label = '';
        while ($oneBased > 0) {
            $oneBased--;
            $label = chr(65 + ($oneBased % 26)).$label;
            $oneBased = intdiv($oneBased, 26);
        }
        return $label;
    }

    /** One atomic batch; do not blindly retry ambiguous network failures on a structural write. */
    public function apply(array $requests): void
    {
        if ($requests === []) {
            return;
        }
        if (count($requests) > 3000 || strlen(json_encode($requests, JSON_THROW_ON_ERROR)) > 1900000) {
            throw new RuntimeException('Sync plan is too large for one safe atomic batch; narrow the initial period.');
        }
        $response = Http::withToken($this->accessToken())->acceptJson()->timeout(120)
            ->post(self::ROOT.$this->spreadsheetId.':batchUpdate', ['requests' => array_values($requests)]);
        if (! $response->successful()) {
            throw new RuntimeException('Google Sheets write failed (HTTP '.$response->status().'); inspect fresh sheet state before retrying.');
        }
        $json = $response->json();
        if (! is_array($json) || count($json['replies'] ?? []) !== count($requests)) {
            throw new RuntimeException('Google Sheets write result could not be verified; inspect fresh sheet state before retrying.');
        }
    }

    private function get(array $query): array
    {
        $response = Http::withToken($this->accessToken())->acceptJson()->timeout(60)
            ->get(self::ROOT.$this->spreadsheetId, $query);
        if (! $response->successful() || ! is_array($response->json())) {
            throw new RuntimeException('Google Sheets read failed (HTTP '.$response->status().').');
        }

        return $response->json();
    }

    private function accessToken(): string
    {
        if ($this->token !== null && $this->tokenExpires > time() + 60) {
            return $this->token;
        }
        $path = realpath($this->credentialsPath);
        if ($path === false || ! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('Private service-account credential file is unavailable.');
        }
        // Refuse credentials served by conventional webroots. Deployment also checks the actual server document root.
        if (preg_match('~(?:^|[/\\\\])(public_html|htdocs|public|wwwroot)(?:[/\\\\]|$)~i', $path)) {
            throw new RuntimeException('Store Sheets credentials outside the public document root.');
        }
        $credential = json_decode((string) file_get_contents($path), true);
        if (! is_array($credential) || ($credential['type'] ?? '') !== 'service_account'
            || ($credential['token_uri'] ?? '') !== self::TOKEN_URL
            || ! filter_var($credential['client_email'] ?? '', FILTER_VALIDATE_EMAIL)
            || ! is_string($credential['private_key'] ?? null)) {
            throw new RuntimeException('Invalid Google service-account credential file.');
        }
        $now = time();
        $jwt = $this->b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)).'.'.
            $this->b64(json_encode(['iss' => $credential['client_email'], 'scope' => 'https://www.googleapis.com/auth/spreadsheets',
                'aud' => self::TOKEN_URL, 'iat' => $now, 'exp' => $now + 3600], JSON_THROW_ON_ERROR));
        $key = openssl_pkey_get_private($credential['private_key']);
        if ($key === false || ! openssl_sign($jwt, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('The service-account signing key is invalid.');
        }
        $response = Http::asForm()->acceptJson()->timeout(30)->post(self::TOKEN_URL, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer', 'assertion' => $jwt.'.'.$this->b64($signature),
        ]);
        $body = $response->json();
        if (! $response->successful() || ! is_string($body['access_token'] ?? null) || $body['access_token'] === '') {
            throw new RuntimeException('Google service-account authentication failed (HTTP '.$response->status().').');
        }
        $this->token = $body['access_token'];
        $this->tokenExpires = $now + min(3600, max(60, (int) ($body['expires_in'] ?? 3600)));

        return $this->token;
    }

    private function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
