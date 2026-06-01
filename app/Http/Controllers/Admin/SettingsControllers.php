<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Models\SmtpServerSetting;
use Illuminate\Support\Facades\Validator;

class SettingsControllers extends Controller
{
    public function getSmtpSettings()
    {
        $settings = SmtpServerSetting::first();
        return response()->json(['success' => true, 'data' => $settings]);
    }

    public function updateSmtpSettings(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'smtp_email' => 'required|email',
            'username' => 'required|string',
            'smtp_host' => 'required|string',
            'smtp_port' => 'required|numeric',
            'smtp_password' => 'required|string',
            'smtp_encryption' => 'required|string|in:tls,ssl,none',
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        $settings = SmtpServerSetting::first();
        if (!$settings) {
            $settings = new SmtpServerSetting();
        }

        $settings->smtp_email = $request->smtp_email;
        $settings->username = $request->username;
        $settings->smtp_host = $request->smtp_host;
        $settings->smtp_port = $request->smtp_port;
        $settings->smtp_password = $request->smtp_password;
        $settings->smtp_encryption = $request->smtp_encryption;
        $settings->save();

        return response()->json(['success' => true, 'message' => 'SMTP Settings updated successfully', 'data' => $settings]);
    }
}