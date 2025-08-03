<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use App\Jobs\SendIndividualEmailJob;
use App\Models\EmailAccount;
use App\Models\EmailTemplate;
use App\Models\EmailContact;
use App\Models\ContactTag;

class IndividualWhatsAppController extends Controller
{
    public function __construct()
    {
        $this->middleware('auth');
    }

    public function create(Request $request)
    {
        $emailAccounts = EmailAccount::where('is_active', true)->get();
        $templates = EmailTemplate::where('is_active', true)->get();
        $contacts = EmailContact::where('user_id', auth()->id())->active()->with('tags')->get();
        $tags = ContactTag::where('user_id', auth()->id())->get();

        if ($emailAccounts->isEmpty()) {
            return redirect()->route('email-accounts.index')->with('error', 'Please configure at least one email account before sending emails.');
        }

        // Pre-fill emails if provided in query string
        $preSelectedEmails = $request->get('emails', '');

        return view('individual-whatsapp.create', compact('emailAccounts', 'templates', 'contacts', 'tags', 'preSelectedEmails'));
    }

    function generateAiContent(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'subject' => 'required',
            'message' => 'nullable|string',
            'type'    => 'required|in:email,whatsapp,sms'
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }
        $subject = $request->subject;
        $message = $request->message ?? '';
        $type = $request->type;
        $temperature = 0.5;
        $max_tokens = 300;
         switch ($type) {
                case 'email':
                    $prompt = "You are a professional assistant.
                    Compose a short and clear email using the following information:

                    Subject: \"$subject\"
                    Context (optional or partial): \"$message\"

                    Tone: Formal and courteous.
                    Length: 3–4 lines.
                    First line 'Dear [Recipient's Name]' should be  as 'Dear Customer' For Every email content.
                    'Best Regards,' should be Best Regards, New Line 'Bastionex Team'\"
                    And Please give subject and message in different indexes sothat I can separate subject and metter individual.
                    The message should feel human-written, avoid clichés, and be relevant to the subject. Include a call to action if appropriate.";
                
                    $temperature = 0.5;
                    $max_tokens  = 300;
                    break;

                case 'whatsapp':
                    $prompt = "You are a messaging assistant.

                    Write a WhatsApp message based on:
                    Subject: \"$subject\"
                    Context (may be blank): \"$message\"

                    Tone: Friendly and natural.
                    Length: 30–200 characters.
                    Make it feel personal, not robotic. Add emojis only if they feel natural.";
                    $temperature = 0.7;
                    $max_tokens  = 200;
                    break;

                case 'sms':
                    $prompt = "You are a communication assistant.
                    Create a short SMS message from the following:
                    Subject: \"$subject\"
                    Optional message: \"$message\"

                    Keep it clear and concise. Max 160 characters. Avoid links unless essential.";
                    $temperature = 0.4;
                    $max_tokens  = 120;
                    break;

                default:
                    return [
                        'status' => false,
                        'message' => 'Invalid prompt type.'
                    ];
            }

        $apiUrl      =    'https://api.openai.com/v1/completions';
        $apiKey      =    env('AI_KEY') ;
        $requestData =  [
                            'model' => "gpt-4",
                            'prompt' => $prompt,
                            'temperature' => $temperature,
                            'max_tokens' => $max_tokens
                        ];
                
        $postFields = json_encode($requestData);
        $curl       = curl_init($apiUrl);
        curl_setopt($curl, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($curl, CURLOPT_HTTPHEADER, [
            'Authorization: Bearer ' . $apiKey,
            'Content-Type: application/json'
        ]);
        curl_setopt($curl, CURLOPT_POST, true);
        curl_setopt($curl, CURLOPT_POSTFIELDS, $postFields);
        $response   = curl_exec($curl);
        $httpCode   = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        //print_r($response);die;
        curl_close($curl);

        if ($httpCode == 200 && isset($data['choices'][0]['message']['content'])) {
                $resp = [
                    'status' => true,
                    'content' => trim($data['choices'][0]['message']['content']),
                ];
                // if($type === 'SMS'){
                //      $parsed = $this->extractSMSMessage($data['choices'][0]['message']['content'], $subject);
                // }else{
                //     $parsed = $this->extractSubjectAndMessage($data['choices'][0]['message']['content']);
                // }
                
            } else {
                $errorMsg = match ($httpCode) {
                    401 => "Unauthorized access.",
                    404 => "Resource not found.",
                    429 => "Quota exceeded. Check your plan and billing.",
                    default => "Unexpected error occurred. HTTP Code: $httpCode"
                };
                $resp = [
                    'status' => false,
                    'message' => $errorMsg
                ];
            }
            $resp = [
                    'status' => true,
                    'content' => "yesss",
                ];

            return response()->json($resp);

    }
    public function send(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'email_account_id' => 'required|exists:email_accounts,id',
            'recipients' => 'required|string',
            'subject' => 'required|string|max:255',
            'body' => 'required|string',
            'send_type' => 'required|in:individual,bulk'
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $validator->errors()
            ], 422);
        }

        // Parse and validate email addresses
        $emailList = $this->parseEmailAddresses($request->recipients);

        if (empty($emailList['valid'])) {
            return response()->json([
                'success' => false,
                'message' => 'No valid email addresses found.',
                'errors' => ['recipients' => ['Please provide at least one valid email address.']]
            ], 422);
        }

        $emailAccount = EmailAccount::findOrFail($request->email_account_id);
        $subject = $request->subject;
        $body = $request->body;
        $validEmails = $emailList['valid'];
        $invalidEmails = $emailList['invalid'];

        try {
            // Send emails based on type
            if ($request->send_type === 'individual') {
                // Send individual emails (each recipient gets their own email)
                foreach ($validEmails as $email) {
                    SendIndividualEmailJob::dispatch($emailAccount, $email, $subject, $body, false);
                }
            } else {
                // Send bulk email (all recipients in one email)
                SendIndividualEmailJob::dispatch($emailAccount, $validEmails, $subject, $body, true);
            }

            $response = [
                'success' => true,
                'message' => 'Emails queued successfully!',
                'summary' => [
                    'total_emails' => count($validEmails),
                    'valid_emails' => count($validEmails),
                    'invalid_emails' => count($invalidEmails),
                    'send_type' => $request->send_type
                ]
            ];

            if (!empty($invalidEmails)) {
                $response['invalid_emails'] = $invalidEmails;
            }

            return response()->json($response);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to queue emails: ' . $e->getMessage()
            ], 500);
        }
    }

    private function parseEmailAddresses($emailString)
    {
        $valid = [];
        $invalid = [];

        // Split by common delimiters
        $emails = preg_split('/[,;\n\r\t]+/', $emailString);

        foreach ($emails as $email) {
            $email = trim($email);
            if (empty($email)) continue;

            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $valid[] = $email;
            } else {
                $invalid[] = $email;
            }
        }

        return [
            'valid' => array_unique($valid),
            'invalid' => array_unique($invalid)
        ];
    }

    public function validateEmails(Request $request)
    {
        $emailList = $this->parseEmailAddresses($request->recipients ?? '');

        return response()->json([
            'valid_count' => count($emailList['valid']),
            'invalid_count' => count($emailList['invalid']),
            'valid_emails' => $emailList['valid'],
            'invalid_emails' => $emailList['invalid']
        ]);
    }
}
