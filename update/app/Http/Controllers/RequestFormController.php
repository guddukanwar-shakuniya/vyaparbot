<?php

namespace App\Http\Controllers;

use App\Models\SellerRequest;
use App\Models\PartnerRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;

class RequestFormController extends Controller
{
    /**
     * Handle Become-a-Seller form submission.
     * POST /api/become-a-seller  (public, no auth required)
     */
    public function submitSeller(Request $request)
    {
        try {
            $validated = $request->validate([
                'name'             => 'required|string|max:255',
                'phone'            => 'required|string|max:30',
                'email'            => 'required|email|max:255',
                'address'          => 'required|string|max:1000',
                'business_name'    => 'nullable|string|max:255',
                'business_type'    => 'nullable|string|max:255',
                'business_details' => 'nullable|string|max:3000',
                'message'          => 'nullable|string|max:3000',
            ]);

            $seller = SellerRequest::create($validated);

            // Log seller request creation
            Log::channel('seller_requests')->info('Seller request created', [
                'request_id' => $seller->id,
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'],
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent()
            ]);

            // Send notification email to admin
            $this->sendSellerNotificationEmail($validated, $seller->id);

            return response()->json([
                'success' => true,
                'message' => 'Your seller request has been submitted successfully! We will contact you soon.',
                'data'    => $seller,
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            Log::channel('seller_requests')->error('Seller request validation failed', [
                'errors' => $e->errors(),
                'ip' => $request->ip()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            Log::channel('seller_requests')->error('Seller request failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'ip' => $request->ip()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong. Please try again.',
            ], 500);
        }
    }

    /**
     * Handle Become-a-Partner form submission.
     * POST /api/become-a-partner  (public, no auth required)
     */
    public function submitPartner(Request $request)
    {
        try {
            $validated = $request->validate([
                'name'             => 'required|string|max:255',
                'phone'            => 'required|string|max:30',
                'email'            => 'required|email|max:255',
                'address'          => 'required|string|max:1000',
                'company_name'     => 'nullable|string|max:255',
                'partnership_type' => 'nullable|string|max:255',
                'message'          => 'nullable|string|max:3000',
            ]);

            $partner = PartnerRequest::create($validated);

            // Log partner request creation
            Log::channel('partner_requests')->info('Partner request created', [
                'request_id' => $partner->id,
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'],
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent()
            ]);

            // Send notification email to admin
            $this->sendPartnerNotificationEmail($validated, $partner->id);

            return response()->json([
                'success' => true,
                'message' => 'Your partner request has been submitted successfully! We will contact you soon.',
                'data'    => $partner,
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            Log::channel('partner_requests')->error('Partner request validation failed', [
                'errors' => $e->errors(),
                'ip' => $request->ip()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => $e->errors(),
            ], 422);
        } catch (\Exception $e) {
            Log::channel('partner_requests')->error('Partner request failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'ip' => $request->ip()
            ]);
            
            return response()->json([
                'success' => false,
                'message' => 'Something went wrong. Please try again.',
            ], 500);
        }
    }

    /**
     * Send seller notification email to admin (MAIL_FROM_ADDRESS).
     */
    private function sendSellerNotificationEmail(array $data, $requestId = null): void
    {
        try {
            
            $adminEmail = env('MAIL_FROM_ADDRESS',"hr@shakuniya.in");
            $appName    = config('app.name');
            $subject = "[{$appName}] New Seller Request Received - {$data['name']}";

            // Log email attempt
            Log::channel('email_logs')->info('Attempting to send seller notification email', [
                'request_id' => $requestId,
                'recipient' => $adminEmail,
                'subject' => $subject,
                'sender_name' => $data['name'],
                'sender_email' => $data['email'],
                'timestamp' => now()->toDateTimeString(),
                
            ]);

            $body  = "Dear Admin,\n\n";
            $body .= "A new seller request has been submitted through the website. Please find the details below:\n\n";
            $body .= "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n";
            $body .= "SUBMISSION DETAILS:\n";
            $body .= "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n\n";
            $body .= "• Full Name        : " . ($data['name']             ?? 'N/A') . "\n";
            $body .= "• Phone Number     : " . ($data['phone']            ?? 'N/A') . "\n";
            $body .= "• Email Address    : " . ($data['email']            ?? 'N/A') . "\n";
            $body .= "• Address          : " . ($data['address']          ?? 'N/A') . "\n";
            $body .= "• Business Name    : " . ($data['business_name']    ?? 'N/A') . "\n";
            $body .= "• Business Type    : " . ($data['business_type']    ?? 'N/A') . "\n";
            $body .= "• Business Details : " . ($data['business_details'] ?? 'N/A') . "\n";
            $body .= "• Additional Message: " . ($data['message']          ?? 'N/A') . "\n\n";
            $body .= "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n\n";
            $body .= "Action Required:\n";
            $body .= "Please log in to the admin panel to review, approve, or reject this request.\n\n";
            $body .= "Best regards,\n";
            $body .= "{$appName} Team\n";
            $body .= "This is an automated notification. Please do not reply to this email.\n";

            Mail::raw($body, function ($message) use ($adminEmail, $subject) {
                $message->to($adminEmail)
                        ->subject($subject);
            });

            // Log successful email send
            Log::channel('email_logs')->info('Seller notification email sent successfully', [
                'request_id' => $requestId,
                'recipient' => $adminEmail,
                'subject' => $subject,
                'timestamp' => now()->toDateTimeString(),
                'status' => 'success'
            ]);

        } catch (\Exception $e) {
            // Log email failure with detailed error
            Log::channel('email_errors')->error('Seller notification email failed', [
                'request_id' => $requestId,
                'recipient' => $adminEmail ?? 'Not configured',
                'error_message' => $e->getMessage(),
                'error_code' => $e->getCode(),
                'error_line' => $e->getLine(),
                'error_file' => $e->getFile(),
                'timestamp' => now()->toDateTimeString(),
                'sender_name' => $data['name'] ?? 'N/A',
                'sender_email' => $data['email'] ?? 'N/A'
            ]);
        }
    }

    /**
     * Send partner notification email to admin (MAIL_FROM_ADDRESS).
     */
    private function sendPartnerNotificationEmail(array $data, $requestId = null): void
    {
        try {
            $adminEmail = env('MAIL_FROM_ADDRESS',"hr@shakuniya.in");
            $appName    = config('app.name');
            $subject = "[{$appName}] New Partner Request Received - {$data['name']}";

            // Log email attempt
            Log::channel('email_logs')->info('Attempting to send partner notification email', [
                'request_id' => $requestId,
                'recipient' => $adminEmail,
                'subject' => $subject,
                'sender_name' => $data['name'],
                'sender_email' => $data['email'],
                'timestamp' => now()->toDateTimeString()

            ]);

            $body  = "Dear Admin,\n\n";
            $body .= "A new partner request has been submitted through the website. Please find the details below:\n\n";
            $body .= "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n";
            $body .= "SUBMISSION DETAILS:\n";
            $body .= "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n\n";
            $body .= "• Full Name         : " . ($data['name']             ?? 'N/A') . "\n";
            $body .= "• Phone Number      : " . ($data['phone']            ?? 'N/A') . "\n";
            $body .= "• Email Address     : " . ($data['email']            ?? 'N/A') . "\n";
            $body .= "• Address           : " . ($data['address']          ?? 'N/A') . "\n";
            $body .= "• Company Name      : " . ($data['company_name']     ?? 'N/A') . "\n";
            $body .= "• Partnership Type  : " . ($data['partnership_type'] ?? 'N/A') . "\n";
            $body .= "• Message           : " . ($data['message']          ?? 'N/A') . "\n\n";
            $body .= "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━\n\n";
            $body .= "Action Required:\n";
            $body .= "Please log in to the admin panel to review, approve, or reject this request.\n\n";
            $body .= "Best regards,\n";
            $body .= "{$appName} Team\n";
            $body .= "This is an automated notification. Please do not reply to this email.\n";

            Mail::raw($body, function ($message) use ($adminEmail, $subject) {
                $message->to($adminEmail)
                        ->subject($subject);
            });

            // Log successful email send
            Log::channel('email_logs')->info('Partner notification email sent successfully', [
                'request_id' => $requestId,
                'recipient' => $adminEmail,
                'subject' => $subject,
                'timestamp' => now()->toDateTimeString(),
                'status' => 'success'
            ]);

        } catch (\Exception $e) {
            // Log email failure with detailed error
            Log::channel('email_errors')->error('Partner notification email failed', [
                'request_id' => $requestId,
                'recipient' => $adminEmail ?? 'Not configured',
                'error_message' => $e->getMessage(),
                'error_code' => $e->getCode(),
                'error_line' => $e->getLine(),
                'error_file' => $e->getFile(),
                'timestamp' => now()->toDateTimeString(),
                'sender_name' => $data['name'] ?? 'N/A',
                'sender_email' => $data['email'] ?? 'N/A'
            ]);
        }
    }
}