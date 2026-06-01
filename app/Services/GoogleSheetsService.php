<?php

namespace App\Services;

use Google\Client as GoogleClient;
use Google\Service\Sheets;
use Google\Service\Sheets\ValueRange;
use Google\Service\Sheets\BatchUpdateSpreadsheetRequest;
use Google\Service\Sheets\Request as SheetsRequest;
use Google\Service\Sheets\AddSheetRequest;
use Google\Service\Sheets\SheetProperties;
use Google\Service\Sheets\GridProperties;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Exception;

class GoogleSheetsService
{
    protected $client;
    protected $service;
    protected $initialized = false;

    /**
     * Initialize with service account JSON
     */
    public function initializeWithCredentials(array $credentials): bool
    {
        try {
            $this->client = new GoogleClient();
            $this->client->setAuthConfig($credentials);
            $this->client->addScope(Sheets::SPREADSHEETS);
            
            $this->service = new Sheets($this->client);
            $this->initialized = true;
            
            Log::info('✅ Google Sheets initialized with credentials');
            return true;
            
        } catch (Exception $e) {
            Log::error('❌ Failed to initialize Google Sheets with credentials', [
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Initialize with auth URL (fetches credentials from URL)
     */
    public function initializeWithAuthUrl(string $authUrl): bool
    {
        try {
            Log::info('Fetching Google credentials from URL', ['url' => $authUrl]);
            
            $response = Http::timeout(30)->get($authUrl);
            
            if (!$response->successful()) {
                Log::error('Failed to fetch Google credentials', [
                    'status' => $response->status(),
                    'body' => $response->body()
                ]);
                return false;
            }
            
            $credentials = $response->json();
            
            if (!isset($credentials['client_email']) || !isset($credentials['private_key'])) {
                Log::error('Invalid credentials format', ['credentials' => array_keys($credentials)]);
                return false;
            }
            
            return $this->initializeWithCredentials($credentials);
            
        } catch (Exception $e) {
            Log::error('❌ Failed to initialize Google Sheets with auth URL', [
                'error' => $e->getMessage(),
                'url' => $authUrl
            ]);
            return false;
        }
    }

    /**
     * Get sheet information
     */
    public function getSheet(string $spreadsheetId, string $sheetName): array
    {
        if (!$this->initialized) {
            throw new Exception('Google Sheets not initialized');
        }

        try {
            // Get spreadsheet metadata
            $spreadsheet = $this->service->spreadsheets->get($spreadsheetId);
            
            // Find sheet by name
            $sheet = null;
            foreach ($spreadsheet->getSheets() as $s) {
                if ($s->getProperties()->getTitle() === $sheetName) {
                    $sheet = $s;
                    break;
                }
            }
            
            if (!$sheet) {
                return [
                    'exists' => false,
                    'message' => "Sheet '{$sheetName}' not found"
                ];
            }
            
            // Get sheet data
            $range = "{$sheetName}!A:Z";
            $response = $this->service->spreadsheets_values->get($spreadsheetId, $range);
            
            return [
                'exists' => true,
                'data' => $response->getValues() ?? [],
                'sheetId' => $sheet->getProperties()->getSheetId(),
                'properties' => [
                    'title' => $sheet->getProperties()->getTitle(),
                    'index' => $sheet->getProperties()->getIndex(),
                    'rowCount' => $sheet->getProperties()->getGridProperties()->getRowCount(),
                    'columnCount' => $sheet->getProperties()->getGridProperties()->getColumnCount()
                ]
            ];
            
        } catch (Exception $e) {
            Log::error('Failed to get sheet', [
                'error' => $e->getMessage(),
                'spreadsheet_id' => $spreadsheetId,
                'sheet_name' => $sheetName
            ]);
            throw $e;
        }
    }

    /**
     * Create a new sheet
     */
    public function createSheet(string $spreadsheetId, string $sheetName, int $rows = 1000, int $cols = 26): bool
    {
        if (!$this->initialized) {
            throw new Exception('Google Sheets not initialized');
        }

        try {
            $addSheetRequest = new AddSheetRequest();
            $sheetProperties = new SheetProperties();
            $gridProperties = new GridProperties();
            
            $gridProperties->setRowCount($rows);
            $gridProperties->setColumnCount($cols);
            
            $sheetProperties->setTitle($sheetName);
            $sheetProperties->setGridProperties($gridProperties);
            
            $addSheetRequest->setProperties($sheetProperties);
            
            $request = new SheetsRequest();
            $request->setAddSheet($addSheetRequest);
            
            $batchRequest = new BatchUpdateSpreadsheetRequest();
            $batchRequest->setRequests([$request]);
            
            $this->service->spreadsheets->batchUpdate($spreadsheetId, $batchRequest);
            
            Log::info("✅ Created new sheet", [
                'spreadsheet' => $spreadsheetId,
                'sheet' => $sheetName
            ]);
            
            return true;
            
        } catch (Exception $e) {
            Log::error('Failed to create sheet', [
                'error' => $e->getMessage(),
                'spreadsheet_id' => $spreadsheetId,
                'sheet_name' => $sheetName
            ]);
            throw $e;
        }
    }

    /**
     * Append data to sheet
     */
    public function appendData(string $spreadsheetId, string $sheetName, $data): array
    {
        if (!$this->initialized) {
            throw new Exception('Google Sheets not initialized');
        }

        try {
            // Convert data to array of arrays format
            $values = $this->formatDataForSheets($data);
            
            $body = new ValueRange();
            $body->setValues($values);
            
            $params = [
                'valueInputOption' => 'USER_ENTERED',
                'insertDataOption' => 'INSERT_ROWS'
            ];
            
            $range = "{$sheetName}!A1";
            $result = $this->service->spreadsheets_values->append(
                $spreadsheetId, 
                $range, 
                $body, 
                $params
            );
            
            $updates = $result->getUpdates();
            
            Log::info("✅ Appended data to sheet", [
                'spreadsheet' => $spreadsheetId,
                'sheet' => $sheetName,
                'cells_updated' => $updates->getUpdatedCells()
            ]);
            
            return [
                'success' => true,
                'updated_cells' => $updates->getUpdatedCells(),
                'updated_range' => $updates->getUpdatedRange(),
                'updated_rows' => $updates->getUpdatedRows()
            ];
            
        } catch (Exception $e) {
            Log::error('Failed to append data to sheet', [
                'error' => $e->getMessage(),
                'spreadsheet_id' => $spreadsheetId,
                'sheet_name' => $sheetName
            ]);
            throw $e;
        }
    }

    /**
     * Push data to sheet (get or create, then append)
     */
    public function pushToSheet(string $authUrl, string $sheetName, string $sheetId, $jsonData): array
    {
        try {
            // Initialize with auth URL
            if (!$this->initializeWithAuthUrl($authUrl)) {
                return [
                    'success' => false,
                    'message' => 'Failed to initialize Google Sheets'
                ];
            }
            
            // Check if sheet exists
            $sheetInfo = $this->getSheet($sheetId, $sheetName);
            
            // Create sheet if it doesn't exist
            if (!$sheetInfo['exists']) {
                $this->createSheet($sheetId, $sheetName);
            }
            
            // Append data
            $result = $this->appendData($sheetId, $sheetName, $jsonData);
            
            return $result;
            
        } catch (Exception $e) {
            Log::error('Failed to push to sheet', [
                'error' => $e->getMessage(),
                'sheet_id' => $sheetId,
                'sheet_name' => $sheetName
            ]);
            
            return [
                'success' => false,
                'message' => $e->getMessage()
            ];
        }
    }

    /**
     * Format data for Google Sheets
     */
    protected function formatDataForSheets($data): array
    {
        // If it's already an array of arrays, use it directly
        if (is_array($data) && isset($data[0]) && is_array($data[0])) {
            return $data;
        }
        
        // If it's a single object/array, convert to a single row
        if (is_array($data) || is_object($data)) {
            return [array_values((array) $data)];
        }
        
        // If it's a scalar, make it a single cell
        return [[(string) $data]];
    }

    /**
     * Clear a sheet
     */
    public function clearSheet(string $spreadsheetId, string $sheetName): bool
    {
        if (!$this->initialized) {
            throw new Exception('Google Sheets not initialized');
        }

        try {
            $range = "{$sheetName}!A:Z";
            $this->service->spreadsheets_values->clear($spreadsheetId, $range, new \Google\Service\Sheets\ClearValuesRequest());
            
            Log::info("✅ Cleared sheet", [
                'spreadsheet' => $spreadsheetId,
                'sheet' => $sheetName
            ]);
            
            return true;
            
        } catch (Exception $e) {
            Log::error('Failed to clear sheet', [
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Delete a sheet
     */
    public function deleteSheet(string $spreadsheetId, int $sheetId): bool
    {
        if (!$this->initialized) {
            throw new Exception('Google Sheets not initialized');
        }

        try {
            $request = new SheetsRequest();
            $request->setDeleteSheet([
                'sheetId' => $sheetId
            ]);
            
            $batchRequest = new BatchUpdateSpreadsheetRequest();
            $batchRequest->setRequests([$request]);
            
            $this->service->spreadsheets->batchUpdate($spreadsheetId, $batchRequest);
            
            Log::info("✅ Deleted sheet", [
                'spreadsheet' => $spreadsheetId,
                'sheet_id' => $sheetId
            ]);
            
            return true;
            
        } catch (Exception $e) {
            Log::error('Failed to delete sheet', [
                'error' => $e->getMessage()
            ]);
            return false;
        }
    }

    /**
     * Check if service is initialized
     */
    public function isInitialized(): bool
    {
        return $this->initialized;
    }
}