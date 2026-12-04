<?php

namespace App\Services\AccountingSheets;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/** REST transport for one private spreadsheet, with optional ownership verification. */
final class GoogleSheetsClient
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const ROOT = 'https://sheets.googleapis.com/v4/spreadsheets/';
    private ?string $token = null;
    private int $tokenExpires = 0;
    private ?array $credential = null;

    public function __construct(
        private readonly string $spreadsheetId,
        private readonly string $credentialsPath,
        private readonly bool $readOnly = false,
        private readonly bool $verifyOwner = false,
    ) {
        if (! preg_match('/^[A-Za-z0-9_-]{15,200}$/D', $spreadsheetId)) {
            throw new RuntimeException('Invalid private spreadsheet ID.');
        }
    }

    /** @return list<array{sheetId:int,title:string,gridProperties:array}> */
    public function sheetProperties(): array
    {
        $properties = array_column($this->get(['fields' => 'sheets(properties(sheetId,title,gridProperties))'])['sheets'] ?? [], 'properties');
        if ($properties === []) {
            throw new RuntimeException('Private spreadsheet has no sheets.');
        }

        return $properties;
    }

    /** @return array<int,array<int,array<int,array>>> Sheet ID, one-based row, zero-based column. */
    public function readEnteredRanges(array $ranges): array
    {
        if ($ranges === []) {
            return [];
        }

        $grid = $this->get([
            'fields' => 'sheets(properties(sheetId),data(startRow,startColumn,rowData(values(userEnteredValue))))',
        ], $ranges);
        $sheets = [];
        foreach ($grid['sheets'] ?? [] as $sheet) {
            if (! isset($sheet['properties']['sheetId'])) {
                throw new RuntimeException('Invalid Sheets range response.');
            }
            $id = (int) $sheet['properties']['sheetId'];
            $sheets[$id] = [];
            foreach ($sheet['data'] ?? [] as $block) {
                $startRow = (int) ($block['startRow'] ?? 0);
                $startColumn = (int) ($block['startColumn'] ?? 0);
                foreach ($block['rowData'] ?? [] as $rowOffset => $row) {
                    foreach ($row['values'] ?? [] as $columnOffset => $cell) {
                        if (isset($cell['userEnteredValue'])) {
                            $sheets[$id][$startRow + $rowOffset + 1][$startColumn + $columnOffset] = $cell['userEnteredValue'];
                        }
                    }
                }
            }
        }

        return $sheets;
    }

    /** @return array{sheets: array<int,array{properties:array,rows:array,notes:array,hiddenColumns:array}>} */
    public function readWorkbook(): array
    {
        $protection = $this->verifyOwner
            ? ',protectedRanges(range,description,warningOnly,editors,requestingUserCanEdit,unprotectedRanges)' : '';
        $metadata = $this->get(['fields' => 'sheets(properties(sheetId,title,index,hidden,gridProperties),basicFilter,tables(tableId,name,range)'.$protection.')']);
        $sheets = [];
        foreach ($metadata['sheets'] ?? [] as $sheet) {
            $properties = $sheet['properties'] ?? [];
            if (! isset($properties['sheetId'], $properties['title'])) {
                throw new RuntimeException('Invalid Sheets metadata response.');
            }
            $id = (int) $properties['sheetId'];
            $sheets[$id] = ['properties' => $properties, 'rows' => [], 'notes' => [], 'hiddenColumns' => []];
            $sheets[$id]['tables'] = $sheet['tables'] ?? [];
            $sheets[$id]['protectedRanges'] = $sheet['protectedRanges'] ?? [];
            $isDecemberSummary = $id === 321055282;
            $isCancellation = $id === CancelledOrdersSheetPlanner::SHEET_ID || CancelledOrdersSheetPlanner::isArchiveTitle($properties['title']);
            $isReport = BankFinanceReportPlanner::isManagedSheetId($id) || BankFinanceReportPlanner::isManagedTitle($properties['title']);
            if (! SheetsSyncPlanner::isManagedTitle($properties['title']) && ! $isDecemberSummary && ! $isCancellation && ! $isReport) {
                continue;
            }
            if ($isReport || SheetsSyncPlanner::isManagedTitle($properties['title'])) {
                $sheets[$id]['basicFilter'] = $sheet['basicFilter'] ?? null;
            }
            $last = (int) ($properties['gridProperties']['rowCount'] ?? 0);
            $columns = (int) ($properties['gridProperties']['columnCount'] ?? 0);
            $minimumColumns = match (true) {
                $isReport => $id === BankFinanceReportPlanner::OPERATOR_SHEET_ID ? 5 : 10,
                $isCancellation => 9,
                $isDecemberSummary => 14,
                default => 25,
            };
            if ($last < ($isCancellation ? 6 : 7) || $columns < $minimumColumns || $last > 50000 || $columns > 128) {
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

    /** A Drive owner can always edit protected ranges. Verify that identity before importing. */
    public function confirmedWorkbookOwner(string $email): bool
    {
        if (! $this->verifyOwner) {
            return false;
        }
        $response = Http::withToken($this->accessToken())->acceptJson()->timeout(15)
            ->get('https://www.googleapis.com/drive/v3/files/'.$this->spreadsheetId, [
                'fields' => 'driveId,owners(emailAddress)',
                'supportsAllDrives' => 'true',
            ]);
        $owners = $response->json('owners');

        return $response->successful() && ! $response->json('driveId')
            && is_array($owners) && count($owners) === 1
            && strcasecmp((string) ($owners[0]['emailAddress'] ?? ''), $email) === 0;
    }

    public function serviceAccountEmail(): string
    {
        return $this->credentials()['client_email'];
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
        if ($this->readOnly) {
            throw new RuntimeException('The private financial workbook export client is read-only.');
        }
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

    private function get(array $query, array $ranges = []): array
    {
        $url = self::ROOT.$this->spreadsheetId;
        $request = Http::withToken($this->accessToken())->acceptJson()->timeout($this->readOnly ? 12 : 60);
        if ($ranges === []) {
            $response = $request->get($url, $query);
        } else {
            // Sheets uses repeated ranges parameters rather than PHP's indexed array syntax.
            $params = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
            foreach ($ranges as $range) {
                $params .= '&ranges='.rawurlencode($range);
            }
            $response = $request->get($url.'?'.$params);
        }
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
        $credential = $this->credentials();
        $scope = 'https://www.googleapis.com/auth/spreadsheets'.($this->readOnly ? '.readonly' : '');
        if ($this->verifyOwner) {
            $scope .= ' https://www.googleapis.com/auth/drive.metadata.readonly';
        }
        $now = time();
        $jwt = $this->b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'], JSON_THROW_ON_ERROR)).'.'.
            $this->b64(json_encode(['iss' => $credential['client_email'], 'scope' => $scope,
                'aud' => self::TOKEN_URL, 'iat' => $now, 'exp' => $now + 3600], JSON_THROW_ON_ERROR));
        $key = openssl_pkey_get_private($credential['private_key']);
        if ($key === false || ! openssl_sign($jwt, $signature, $key, OPENSSL_ALGO_SHA256)) {
            throw new RuntimeException('The service-account signing key is invalid.');
        }
        $response = Http::asForm()->acceptJson()->timeout($this->readOnly ? 10 : 30)->post(self::TOKEN_URL, [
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

    private function credentials(): array
    {
        if ($this->credential !== null) {
            return $this->credential;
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
        return $this->credential = $credential;
    }

    private function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
