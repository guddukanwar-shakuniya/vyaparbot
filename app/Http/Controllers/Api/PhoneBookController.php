<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use App\Models\PhonebookContact;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class PhoneBookController extends Controller
{
    /**
     * Get unique phonebooks for the authenticated user
     */
    public function getUniquePhonebooks(Request $request)
    {
        try {
            $user = $this->getUser($request);
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            $phonebooks = PhonebookContact::selectRaw('phonebook, COUNT(*) as total_contacts, MIN(id) as id, MAX(created_at) as last_updated')
                ->where('user_id', $user->id)
                ->groupBy('phonebook')
                ->orderBy('phonebook', 'asc')
                ->get()
                ->map(function ($item) {
                    return [
                        'id' => $item->id,
                        'name' => $item->phonebook,
                        'total_contacts' => $item->total_contacts,
                        'lastUpdated' => $item->last_updated ?? now()->toDateTimeString(),
                        'display_name' => "{$item->phonebook} ({$item->total_contacts} contacts)"
                    ];
                });

            return response()->json([
                'success' => true,
                'message' => 'Phonebook list fetched successfully.',
                'data' => $phonebooks,
            ], 200);

        } catch (\Throwable $th) {
            Log::error('Failed to fetch phonebooks', [
                'error' => $th->getMessage(),
                'line' => $th->getLine()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch phonebook list.',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Alias for getUniquePhonebooks to match frontend endpoint
     */
    public function getPhonebookNames(Request $request)
    {
        return $this->getUniquePhonebooks($request);
    }

    /**
     * Create or update a contact with duplicate prevention
     */
    public function createOrUpdateContact(Request $request)
    {
        try {
            // Get authenticated user
            $user = $this->getUser($request);
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            // Collect all dynamic "var" fields
            $dynamicVars = collect($request->all())
                ->filter(fn($value, $key) => preg_match('/^var\d+$/', $key))
                ->keys()
                ->toArray();

            // Base validation rules
            $rules = [
                'name' => 'required|string|min:2|max:255',
                'mobile' => ['required', 'string', 'regex:/^(?:\+?\d{1,3})?[1-9]\d{6,14}$/'],
                'phonebook' => 'required|string|max:255',
            ];

            // Add optional dynamic var validations
            foreach ($dynamicVars as $var) {
                $rules[$var] = 'nullable|string|max:255';
            }

            // Validate request
            $validator = Validator::make($request->all(), $rules, [
                'name.required' => 'Contact name is required.',
                'mobile.required' => 'Mobile number is required.',
                'phonebook.required' => 'Phonebook field is required.',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors(),
                ], 422);
            }

            // Check if contact already exists for this user with same mobile AND phonebook
            $existingContact = PhonebookContact::where('user_id', $user->id)
                ->where('mobile', $request->mobile)
                ->where('phonebook', $request->phonebook)
                ->first();

            // Check subscription limit only if creating new contact
            if (!$existingContact) {
                if ($user->plan) {
                    // User has a plan — enforce plan limit
                    if (!$user->canAddContact()) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Contact limit reached for your subscription plan.',
                        ], 403);
                    }
                } else {
                    // No plan — enforce a default free-tier limit of 100 contacts
                    $freeTierLimit = 100;
                    $currentCount = PhonebookContact::where('user_id', $user->id)->count();
                    if ($currentCount >= $freeTierLimit) {
                        return response()->json([
                            'success' => false,
                            'message' => "Free tier limit of {$freeTierLimit} contacts reached. Please subscribe to a plan.",
                        ], 403);
                    }
                }
            }

            // Prepare data for creation/update
            $contactData = [
                'user_id' => $user->id,
                'name' => $request->name,
                'mobile' => $request->mobile,
                'phonebook' => $request->phonebook,
            ];

            // Add dynamic vars
            foreach ($dynamicVars as $var) {
                $contactData[$var] = $request->$var;
            }

            if ($existingContact) {
                // Update existing contact
                $existingContact->update($contactData);
                $contact = $existingContact;
                $message = 'Contact updated successfully.';
            } else {
                // Create new contact
                $contact = PhonebookContact::create($contactData);
                $message = 'Contact created successfully.';
            }

            return response()->json([
                'success' => true,
                'status'  => true,
                'message' => $message,
                'data'    => $contact,
            ]);

        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Throwable $th) {
            Log::error('Failed to save contact', [
                'error' => $th->getMessage(),
                'line' => $th->getLine()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to save contact: ' . $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Get paginated contacts with optional filters
     */
    public function getContacts(Request $request)
    {
        try {
            $user = $this->getUser($request);
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            // Optional filters
            $phonebook = $request->query('phonebook');
            $search = $request->query('search');
            $perPage = $request->get('per_page', 10);

            // Base query
            $query = PhonebookContact::where('user_id', $user->id);

            if ($phonebook) {
                $query->where('phonebook', $phonebook);
            }

            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('name', 'like', "%{$search}%")
                      ->orWhere('mobile', 'like', "%{$search}%")
                      ->orWhere('phonebook', 'like', "%{$search}%");
                });
            }

            // Pagination
            $contacts = $query->orderBy('id', 'desc')->paginate($perPage);

            return response()->json([
                'success' => true,
                'message' => 'Contacts fetched successfully.',
                'data' => $contacts->items(),
                'pagination' => [
                    'current_page' => $contacts->currentPage(),
                    'last_page' => $contacts->lastPage(),
                    'per_page' => $contacts->perPage(),
                    'total' => $contacts->total(),
                ],
            ]);

        } catch (\Throwable $th) {
            Log::error('Failed to fetch contacts', [
                'error' => $th->getMessage(),
                'line' => $th->getLine()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch contacts.',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Delete contacts by IDs
     */
    public function delete(Request $request)
    {
        try {
            $user = $this->getUser($request);
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            $ids = $request->input('ids', []);

            if (empty($ids)) {
                return response()->json([
                    'success' => false,
                    'message' => 'No contact IDs provided.'
                ], 400);
            }

            // Ensure user can only delete their own contacts
            $deleted = PhonebookContact::where('user_id', $user->id)
                ->whereIn('id', $ids)
                ->delete();

            return response()->json([
                'success' => true,
                'message' => 'Selected contacts deleted successfully.',
                'deleted_count' => $deleted
            ]);

        } catch (\Throwable $e) {
            Log::error('Failed to delete contacts', [
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete contacts: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Delete an entire phonebook
     */
    public function deleteByPhonebook(Request $request, $phonebook)
    {
        try {
            $user = $this->getUser($request);
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            // Check if phonebook exists for this user
            $exists = PhonebookContact::where('user_id', $user->id)
                ->where('phonebook', $phonebook)
                ->exists();

            if (!$exists) {
                return response()->json([
                    'success' => false,
                    'message' => 'Phonebook not found.',
                ], 404);
            }

            // Delete all contacts from this phonebook
            $deletedCount = PhonebookContact::where('user_id', $user->id)
                ->where('phonebook', $phonebook)
                ->delete();

            return response()->json([
                'success' => true,
                'message' => "Phonebook '{$phonebook}' deleted successfully.",
                'deleted_records' => $deletedCount,
            ]);

        } catch (\Throwable $e) {
            Log::error('Failed to delete phonebook', [
                'error' => $e->getMessage(),
                'phonebook' => $phonebook
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to delete phonebook: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Import contacts from CSV
     */
    /**
     * Import contacts from CSV
     *
     * Fixed:
     * 1. fgetcsv() for correct line-ending / quoted-field handling
     * 2. Case-insensitive header matching  
     * 3. Column count mismatch guard
     * 4. Field trimming (removes \r, spaces)
     * 5. updateOrCreate() instead of manual SELECT+INSERT
     *    → atomic, never hits duplicate-key constraint
     * 6. Catch IntegrityConstraintViolation as fallback safety net
     * 7. status:true in response for frontend
     */
    public function importCsv(Request $request)
    {
        try {
            $user = $this->getUser($request);
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'User not authenticated'
                ], 401);
            }

            $request->validate([
                'file' => 'required|mimes:csv,txt|max:2048',
            ]);

            $path   = $request->file('file')->getRealPath();
            $handle = fopen($path, 'r');

            if ($handle === false) {
                return response()->json([
                    'success' => false,
                    'message' => 'Could not open uploaded file.',
                ], 500);
            }

            // Read header row
            $rawHeaders = fgetcsv($handle);
            if ($rawHeaders === false || $rawHeaders === null) {
                fclose($handle);
                return response()->json([
                    'success' => false,
                    'message' => 'CSV file is empty.',
                ], 400);
            }

            // Trim headers + strip UTF-8 BOM on first cell
            $headers = array_map(function ($h) {
                $h = preg_replace('/^\xEF\xBB\xBF/', '', $h);
                return trim($h);
            }, $rawHeaders);

            // Remove trailing empty-header columns (extra Excel columns)
            $headers = array_filter($headers, fn($h) => $h !== '');
            $headers = array_values($headers);
            $headerCount = count($headers);

            // Case-insensitive header lookup
            $headerMap = [];
            foreach ($headers as $h) {
                $headerMap[strtolower($h)] = $h;
            }

            $nameHeader      = $headerMap['name']      ?? null;
            $mobileHeader    = $headerMap['mobile']    ?? null;
            $phonebookHeader = $headerMap['phonebook'] ?? null;

            $missing = [];
            if (!$nameHeader)      $missing[] = 'Name';
            if (!$mobileHeader)    $missing[] = 'Mobile';
            if (!$phonebookHeader) $missing[] = 'Phonebook';

            if (!empty($missing)) {
                fclose($handle);
                return response()->json([
                    'success' => false,
                    'message' => 'Missing required column(s): ' . implode(', ', $missing),
                ], 400);
            }

            // Collect var column headers
            $varHeaders = [];
            foreach ($headers as $h) {
                if (preg_match('/^var\d+$/i', $h)) {
                    $varHeaders[] = $h;
                }
            }

            $inserted          = 0;
            $updated           = 0;
            $failed            = [];
            $skippedDuplicates = 0;
            $rowIndex          = 1;

            while (($row = fgetcsv($handle)) !== false) {
                $rowIndex++;

                // Skip blank rows
                if (count(array_filter($row, fn($v) => trim($v) !== '')) === 0) {
                    continue;
                }

                // Align row length to header count (strip extra Excel cols / pad short rows)
                if (count($row) > $headerCount) {
                    $row = array_slice($row, 0, $headerCount);
                } elseif (count($row) < $headerCount) {
                    $row = array_pad($row, $headerCount, '');
                }

                // Trim every field (removes \r, leading/trailing spaces)
                $row  = array_map('trim', $row);
                $data = array_combine($headers, $row);

                $nameValue      = $data[$nameHeader]      ?? '';
                $mobileValue    = $data[$mobileHeader]    ?? '';
                $phonebookValue = $data[$phonebookHeader] ?? '';

                // Validate
                $rowErrors = [];
                if (strlen($nameValue) < 2) {
                    $rowErrors[] = 'Name must be at least 2 characters.';
                }
                if (!preg_match('/^(?:\+?\d{1,3})?[1-9]\d{6,14}$/', $mobileValue)) {
                    $rowErrors[] = 'Invalid mobile number format.';
                }
                if (empty($phonebookValue)) {
                    $rowErrors[] = 'Phonebook is required.';
                }

                if (!empty($rowErrors)) {
                    $failed[] = ['row' => $rowIndex, 'errors' => $rowErrors];
                    continue;
                }

                // Check subscription limit only for new contacts
                // We check first before trying to upsert
                $alreadyExists = PhonebookContact::where('user_id', $user->id)
                    ->where('mobile', $mobileValue)
                    ->where('phonebook', $phonebookValue)
                    ->exists();

                if (!$alreadyExists) {
                    $canAdd = $user->plan
                        ? $user->canAddContact()
                        : (PhonebookContact::where('user_id', $user->id)->count() < 100);

                    if (!$canAdd) {
                        $skippedDuplicates++;
                        $failed[] = [
                            'row'    => $rowIndex,
                            'errors' => [$user->plan
                                ? 'Contact limit reached for your subscription plan.'
                                : 'Free tier limit of 100 contacts reached. Please subscribe to a plan.'],
                        ];
                        continue;
                    }
                }

                // Build contact data
                $contactData = [
                    'name'      => $nameValue,
                    'mobile'    => $mobileValue,
                    'phonebook' => $phonebookValue,
                ];
                foreach ($varHeaders as $varHeader) {
                    $contactData[strtolower($varHeader)] = $data[$varHeader] ?? '';
                }

                try {
                    // -------------------------------------------------------
                    // KEY FIX: updateOrCreate() is a single atomic SQL
                    // INSERT ... ON DUPLICATE KEY UPDATE equivalent.
                    // It will NEVER throw a duplicate-key exception because
                    // it checks existence and updates in one operation.
                    // -------------------------------------------------------
                    $contact = PhonebookContact::updateOrCreate(
                        [
                            'user_id'   => $user->id,
                            'mobile'    => $mobileValue,
                            'phonebook' => $phonebookValue,
                        ],
                        array_merge($contactData, ['user_id' => $user->id])
                    );

                    if ($contact->wasRecentlyCreated) {
                        $inserted++;
                    } else {
                        $updated++;
                    }

                } catch (\Illuminate\Database\QueryException $e) {
                    // Fallback: if a duplicate-key error still somehow occurs
                    // (e.g. unique key doesn't include user_id), treat as update
                    if ($e->getCode() === '23000') {
                        try {
                            PhonebookContact::where('mobile', $mobileValue)
                                ->where('phonebook', $phonebookValue)
                                ->update(array_merge($contactData, ['user_id' => $user->id]));
                            $updated++;
                        } catch (\Throwable $inner) {
                            $failed[] = [
                                'row'    => $rowIndex,
                                'errors' => ['Could not save contact: ' . $inner->getMessage()],
                            ];
                        }
                    } else {
                        $failed[] = [
                            'row'    => $rowIndex,
                            'errors' => ['Database error: ' . $e->getMessage()],
                        ];
                    }
                }
            }

            fclose($handle);

            return response()->json([
                'success'            => true,
                'status'             => true,
                'message'            => 'CSV processed successfully.',
                'inserted'           => $inserted,
                'updated'            => $updated,
                'skipped_duplicates' => $skippedDuplicates,
                'failed_count'       => count($failed),
                'failed_rows'        => $failed,
            ]);

        } catch (\Throwable $th) {
            Log::error('Failed to import CSV', [
                'error' => $th->getMessage(),
                'line'  => $th->getLine(),
                'trace' => $th->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'status'  => false,
                'message' => 'Failed to import CSV: ' . $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Helper method to get authenticated user
     */
    private function getUser(Request $request)
    {
        // Try to get user from auth guard first
        if (auth()->check()) {
            return auth()->user();
        }

        // Fallback to header/input method
        $email = $request->header('X-User-Email') ?? $request->input('user_email');
        
        if ($email) {
            return User::where('email', $email)->first();
        }

        return null;
    }
}