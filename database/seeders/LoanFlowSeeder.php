<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Flow;
use App\Models\FlowNode;
use App\Models\FlowEdge;
use Illuminate\Support\Facades\DB;

/**
 * LoanFlowSeeder
 *
 * Creates the "Loan Assistance Automation" admin common flow.
 *
 * Flow covers:
 *  1. Welcome message + loan type selection (Button)
 *  2. Eligibility data collection (name, mobile, income, city, employment, amount)
 *  3. Income eligibility condition  → not-eligible branch OR eligible path
 *  4. EMI information
 *  5. Document requirements
 *  6. Sales agent assignment
 *  7. Delay 1 hour → Follow-up #1
 *  8. Delay 24 hours → Follow-up #2
 *  9. Final confirmation message
 *
 * Run: php artisan db:seed --class=LoanFlowSeeder
 * Idempotent: deletes existing flow with same name before re-seeding.
 */
class LoanFlowSeeder extends Seeder
{
    public function run(): void
    {
        // ── Idempotent: remove any previous seed so re-runs are safe ──────────
        Flow::where('name', 'Loan Assistance Automation')
            ->where('is_admin_flow', true)
            ->each(fn($f) => $f->delete());

        DB::transaction(function () {
            // ── Create the flow record ────────────────────────────────────────
            $flow = Flow::create([
                'name'          => 'Loan Assistance Automation',
                'description'   => 'Complete automated loan inquiry & follow-up system for WhatsApp chatbot. Covers greeting, loan selection, eligibility check, EMI info, agent handoff, and scheduled follow-ups.',
                'is_admin_flow' => true,
                'status'        => 'active',   // immediately visible to all users
                'user_id'       => null,
            ]);

            // ── Insert nodes ──────────────────────────────────────────────────
            $rawNodes = $this->nodes();

            FlowNode::insert(array_map(function ($node) use ($flow) {
                $d = $node['data'];
                return [
                    'flow_id'      => $flow->id,
                    'reactflow_id' => $node['id'],
                    'type'         => $d['nodeType'] ?? $d['type'] ?? 'custom',
                    'label'        => $d['label'] ?? '',
                    'data'         => json_encode($d),
                    'position'     => json_encode($node['position']),
                    'created_at'   => now(),
                    'updated_at'   => now(),
                ];
            }, $rawNodes));

            // ── Insert edges ──────────────────────────────────────────────────
            FlowEdge::insert(array_map(function ($edge) use ($flow) {
                return [
                    'flow_id'       => $flow->id,
                    'source'        => $edge['source'],
                    'target'        => $edge['target'],
                    'source_handle' => $edge['sourceHandle'] ?? null,
                    'target_handle' => $edge['targetHandle'] ?? null,
                    'data'          => json_encode($edge),
                    'created_at'    => now(),
                    'updated_at'    => now(),
                ];
            }, $this->edges()));

            $nodeCount = count($rawNodes);
            $edgeCount = count($this->edges());

            $this->command->info("✅ Loan Assistance Automation flow created (ID: {$flow->id}) — {$nodeCount} nodes, {$edgeCount} edges");
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // NODE DEFINITIONS
    // ─────────────────────────────────────────────────────────────────────────
    private function nodes(): array
    {
        return [

            // ── N1: Console / Source ─────────────────────────────────────────
            [
                'id'       => 'loan_n1',
                'type'     => 'custom',
                'position' => ['x' => 60, 'y' => 320],
                'data'     => [
                    'label'    => 'Console',
                    'desc'     => 'WA Chatbot',
                    'type'     => 'source',
                    'nodeType' => 'source',
                    'handles'  => ['source'],
                    'hasConfig' => true,
                    'config'   => [
                        'source'    => 'WA Chatbot',
                        'enabled'   => true,
                        'nodeType'  => 'source',
                        'label'     => 'Console',
                        'desc'      => 'WA Chatbot',
                        'handles'   => ['source'],
                        'hasConfig' => true,
                    ],
                ],
            ],

            // ── N2: Welcome + Loan Selection ─────────────────────────────────
            [
                'id'       => 'loan_n2',
                'type'     => 'custom',
                'position' => ['x' => 400, 'y' => 320],
                'data'     => [
                    'label'    => 'Welcome & Loan Selection',
                    'desc'     => 'Greet user and present loan type options',
                    'type'     => 'send_message',
                    'nodeType' => 'send_message',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'enabled'       => true,
                        'type'          => 'Button message',
                        'content'       => "Welcome to Loan Assistance Service 👋\n\nI'm here to help you find the right loan.\n\nPlease select the type of loan you are interested in:",
                        'buttons'       => [
                            ['id' => 'btn1', 'text' => '🏠 Home Loan'],
                            ['id' => 'btn2', 'text' => '💳 Personal Loan'],
                            ['id' => 'btn3', 'text' => '💼 Business Loan'],
                            ['id' => 'btn4', 'text' => '🚗 Car Loan'],
                            ['id' => 'btn5', 'text' => '🥇 Gold Loan'],
                        ],
                        'saveResponse'  => true,
                        'variableName'  => 'loan_type',
                        'nodeType'      => 'send_message',
                        'label'         => 'Welcome & Loan Selection',
                        'desc'          => 'Greet user and present loan type options',
                        'handles'       => ['target', 'source'],
                        'hasConfig'     => true,
                    ],
                ],
            ],

            // ── N3: Collect Full Name ────────────────────────────────────────
            [
                'id'       => 'loan_n3',
                'type'     => 'custom',
                'position' => ['x' => 750, 'y' => 320],
                'data'     => [
                    'label'    => 'Collect — Full Name',
                    'desc'     => 'Ask user for full name',
                    'type'     => 'send_message',
                    'nodeType' => 'send_message',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'enabled'      => true,
                        'type'         => 'Simple text',
                        'content'      => "Great choice! Let's get started with your *{{loan_type}}* application. 📋\n\nPlease enter your *Full Name*:",
                        'saveResponse' => true,
                        'variableName' => 'applicant_name',
                        'nodeType'     => 'send_message',
                        'label'        => 'Collect — Full Name',
                        'desc'         => 'Ask user for full name',
                        'handles'      => ['target', 'source'],
                        'hasConfig'    => true,
                    ],
                ],
            ],

            // ── N4: Collect Mobile Number ────────────────────────────────────
            [
                'id'       => 'loan_n4',
                'type'     => 'custom',
                'position' => ['x' => 1100, 'y' => 320],
                'data'     => [
                    'label'    => 'Collect — Mobile Number',
                    'desc'     => 'Ask user for mobile number',
                    'type'     => 'send_message',
                    'nodeType' => 'send_message',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'enabled'      => true,
                        'type'         => 'Simple text',
                        'content'      => "Thank you, *{{applicant_name}}*! 📱\n\nPlease enter your *10-digit Mobile Number* for verification:",
                        'saveResponse' => true,
                        'variableName' => 'mobile_number',
                        'nodeType'     => 'send_message',
                        'label'        => 'Collect — Mobile Number',
                        'desc'         => 'Ask user for mobile number',
                        'handles'      => ['target', 'source'],
                        'hasConfig'    => true,
                    ],
                ],
            ],

            // ── N5: Collect Monthly Income ───────────────────────────────────
            [
                'id'       => 'loan_n5',
                'type'     => 'custom',
                'position' => ['x' => 1450, 'y' => 320],
                'data'     => [
                    'label'    => 'Collect — Monthly Income',
                    'desc'     => 'Ask user for monthly income to check eligibility',
                    'type'     => 'send_message',
                    'nodeType' => 'send_message',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'enabled'      => true,
                        'type'         => 'Simple text',
                        'content'      => "💰 To check your loan eligibility, please enter your *Monthly Income* (in ₹):\n\n_Example: 35000_",
                        'saveResponse' => true,
                        'variableName' => 'monthly_income',
                        'nodeType'     => 'send_message',
                        'label'        => 'Collect — Monthly Income',
                        'desc'         => 'Ask user for monthly income to check eligibility',
                        'handles'      => ['target', 'source'],
                        'hasConfig'    => true,
                    ],
                ],
            ],

            // ── N6: Collect City ─────────────────────────────────────────────
            [
                'id'       => 'loan_n6',
                'type'     => 'custom',
                'position' => ['x' => 1800, 'y' => 320],
                'data'     => [
                    'label'    => 'Collect — City',
                    'desc'     => 'Ask user for their city',
                    'type'     => 'send_message',
                    'nodeType' => 'send_message',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'enabled'      => true,
                        'type'         => 'Simple text',
                        'content'      => "🏙️ Please enter your *City*:\n\n_Example: Mumbai, Delhi, Bangalore_",
                        'saveResponse' => true,
                        'variableName' => 'city',
                        'nodeType'     => 'send_message',
                        'label'        => 'Collect — City',
                        'desc'         => 'Ask user for their city',
                        'handles'      => ['target', 'source'],
                        'hasConfig'    => true,
                    ],
                ],
            ],

            // ── N7: Collect Employment Type ──────────────────────────────────
            [
                'id'       => 'loan_n7',
                'type'     => 'custom',
                'position' => ['x' => 2150, 'y' => 320],
                'data'     => [
                    'label'    => 'Collect — Employment Type',
                    'desc'     => 'Ask user for employment type via button',
                    'type'     => 'send_message',
                    'nodeType' => 'send_message',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'enabled'      => true,
                        'type'         => 'Button message',
                        'content'      => "💼 Please select your *Employment Type*:",
                        'buttons'      => [
                            ['id' => 'emp1', 'text' => '👔 Salaried'],
                            ['id' => 'emp2', 'text' => '🏢 Self Employed'],
                        ],
                        'saveResponse' => true,
                        'variableName' => 'employment_type',
                        'nodeType'     => 'send_message',
                        'label'        => 'Collect — Employment Type',
                        'desc'         => 'Ask user for employment type via button',
                        'handles'      => ['target', 'source'],
                        'hasConfig'    => true,
                    ],
                ],
            ],

            // ── N8: Collect Loan Amount ──────────────────────────────────────
            [
                'id'       => 'loan_n8',
                'type'     => 'custom',
                'position' => ['x' => 2500, 'y' => 320],
                'data'     => [
                    'label'    => 'Collect — Loan Amount',
                    'desc'     => 'Ask required loan amount',
                    'type'     => 'send_message',
                    'nodeType' => 'send_message',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'enabled'      => true,
                        'type'         => 'Simple text',
                        'content'      => "💵 Almost done! Please enter the *Required Loan Amount* (in ₹):\n\n_Example: 500000_",
                        'saveResponse' => true,
                        'variableName' => 'loan_amount',
                        'nodeType'     => 'send_message',
                        'label'        => 'Collect — Loan Amount',
                        'desc'         => 'Ask required loan amount',
                        'handles'      => ['target', 'source'],
                        'hasConfig'    => true,
                    ],
                ],
            ],

            // ── N9: Eligibility Condition ────────────────────────────────────
            [
                'id'       => 'loan_n9',
                'type'     => 'custom',
                'position' => ['x' => 2850, 'y' => 320],
                'data'     => [
                    'label'    => 'Eligibility Check',
                    'desc'     => 'Check income ≥ ₹15,000 to determine eligibility',
                    'type'     => 'condition',
                    'nodeType' => 'condition',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'routerEnabled'      => true,
                        'customInputEnabled' => true,
                        'customInputValue'   => '{{monthly_income}}',
                        'conditions'         => [
                            [
                                'id'         => 'elig_cond_1',
                                'field'      => 'monthly_income',
                                'variable'   => 'monthly_income',
                                'operator'   => '>=',
                                'value'      => '15000',
                                'type'       => 'number',
                                'nextNodeId' => 'loan_n11',
                                'label'      => 'Monthly Income ≥ ₹15,000',
                            ],
                        ],
                        'defaultNextNodeId'  => 'loan_n10',
                        'nodeType'           => 'condition',
                        'label'              => 'Eligibility Check',
                        'desc'               => 'Check income ≥ ₹15,000 to determine eligibility',
                        'handles'            => ['target', 'source'],
                        'hasConfig'          => true,
                    ],
                ],
            ],

            // ── N10: Not Eligible Message ────────────────────────────────────
            [
                'id'       => 'loan_n10',
                'type'     => 'custom',
                'position' => ['x' => 2850, 'y' => 620],
                'data'     => [
                    'label'    => 'Not Eligible',
                    'desc'     => 'Inform user income does not meet minimum threshold',
                    'type'     => 'send_message',
                    'nodeType' => 'send_message',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'enabled'  => true,
                        'type'     => 'Simple text',
                        'content'  => "⚠️ We're sorry, *{{applicant_name}}*.\n\nBased on your monthly income of *₹{{monthly_income}}*, you may not currently meet the minimum eligibility criteria for this loan.\n\n📌 *Minimum income required:* ₹15,000/month\n\n💡 *What you can do:*\n• Apply for a smaller loan amount\n• Add a co-applicant with higher income\n• Improve your CIBIL credit score\n• Explore Government loan schemes\n\n📞 For personalised advice: *1800-XXX-XXXX*\n\nThank you for your interest — we hope to assist you soon! 🙏",
                        'nodeType' => 'send_message',
                        'label'    => 'Not Eligible',
                        'desc'     => 'Inform user income does not meet minimum threshold',
                        'handles'  => ['target', 'source'],
                        'hasConfig' => true,
                    ],
                ],
            ],

            // ── N11: EMI Information ─────────────────────────────────────────
            [
                'id'       => 'loan_n11',
                'type'     => 'custom',
                'position' => ['x' => 3200, 'y' => 320],
                'data'     => [
                    'label'    => 'EMI Information',
                    'desc'     => 'Send estimated EMI and loan details to eligible user',
                    'type'     => 'send_message',
                    'nodeType' => 'send_message',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'enabled'  => true,
                        'type'     => 'Simple text',
                        'content'  => "✅ Great news, *{{applicant_name}}*! You are eligible for the loan.\n\n📊 *Estimated Loan Details:*\n━━━━━━━━━━━━━━━━━━━━\n🏷️ Loan Type: *{{loan_type}}*\n💵 Requested Amount: *₹{{loan_amount}}*\n📅 Tenure Options: 12 to 84 months\n📈 Interest Rate: Starting from *8.5% p.a.*\n💳 Estimated EMI: *₹15,000 – ₹25,000/month*\n━━━━━━━━━━━━━━━━━━━━\n\n⚡ *Benefits:*\n✓ Quick 48-hour approval\n✓ Minimal documentation\n✓ Doorstep service available\n✓ Flexible repayment options\n\n_Note: Final EMI depends on approved amount, tenure & credit score._",
                        'nodeType' => 'send_message',
                        'label'    => 'EMI Information',
                        'desc'     => 'Send estimated EMI and loan details to eligible user',
                        'handles'  => ['target', 'source'],
                        'hasConfig' => true,
                    ],
                ],
            ],

            // ── N12: Document Requirements ───────────────────────────────────
            [
                'id'       => 'loan_n12',
                'type'     => 'custom',
                'position' => ['x' => 3560, 'y' => 320],
                'data'     => [
                    'label'    => 'Document Requirements',
                    'desc'     => 'Send tailored document checklist based on employment type',
                    'type'     => 'send_message',
                    'nodeType' => 'send_message',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'enabled'  => true,
                        'type'     => 'Simple text',
                        'content'  => "📄 *Required Documents for {{loan_type}}*\n━━━━━━━━━━━━━━━━━━━━\n\n👔 *Salaried Applicants:*\n✅ Aadhaar Card (Front & Back)\n✅ PAN Card\n✅ Last 3 months Salary Slips\n✅ Last 6 months Bank Statement\n✅ Employment Letter / Offer Letter\n\n🏢 *Self Employed Applicants:*\n✅ Aadhaar Card (Front & Back)\n✅ PAN Card\n✅ Last 2 years ITR with computation\n✅ Business Registration Certificate\n✅ Last 12 months Bank Statement\n\n📋 *Common Documents:*\n✅ Passport-size photograph\n✅ Property documents _(for Home/Business Loan)_\n━━━━━━━━━━━━━━━━━━━━\n📱 Please keep these ready for faster processing.",
                        'nodeType' => 'send_message',
                        'label'    => 'Document Requirements',
                        'desc'     => 'Send tailored document checklist based on employment type',
                        'handles'  => ['target', 'source'],
                        'hasConfig' => true,
                    ],
                ],
            ],

            // ── N13: Agent Assignment ────────────────────────────────────────
            [
                'id'       => 'loan_n13',
                'type'     => 'custom',
                'position' => ['x' => 3920, 'y' => 320],
                'data'     => [
                    'label'    => 'Assign to Sales Agent',
                    'desc'     => 'Transfer qualified lead to loan sales agent',
                    'type'     => 'agent_transfer',
                    'nodeType' => 'agent_transfer',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'enabledAgent' => true,
                        'agentEmail'   => '',
                        'agentID'      => 0,
                        'delayvalue'   => 0,
                        'transferMode' => 'auto',
                        'leadStatus'   => 'Interested',
                        'nodeType'     => 'agent_transfer',
                        'label'        => 'Assign to Sales Agent',
                        'desc'         => 'Transfer qualified lead to loan sales agent',
                        'handles'      => ['target', 'source'],
                        'hasConfig'    => true,
                    ],
                ],
            ],

            // ── N14: Delay 1 Hour ────────────────────────────────────────────
            [
                'id'       => 'loan_n14',
                'type'     => 'custom',
                'position' => ['x' => 4280, 'y' => 320],
                'data'     => [
                    'label'    => 'Wait — 1 Hour',
                    'desc'     => 'Pause 1 hour before first follow-up',
                    'type'     => 'delay',
                    'nodeType' => 'delay',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'delayvalue' => 3600,
                        'enabledDLY' => true,
                        'nodeType'   => 'delay',
                        'label'      => 'Wait — 1 Hour',
                        'desc'       => 'Pause 1 hour before first follow-up',
                        'handles'    => ['target', 'source'],
                        'hasConfig'  => true,
                    ],
                ],
            ],

            // ── N15: Follow-up #1 (1 hour) ───────────────────────────────────
            [
                'id'       => 'loan_n15',
                'type'     => 'custom',
                'position' => ['x' => 4640, 'y' => 320],
                'data'     => [
                    'label'    => 'Follow-up #1 (After 1 Hour)',
                    'desc'     => 'First gentle follow-up with CTA buttons',
                    'type'     => 'send_message',
                    'nodeType' => 'send_message',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'enabled'  => true,
                        'type'     => 'Button message',
                        'content'  => "👋 Hi *{{applicant_name}}*, this is a gentle reminder!\n\nDo you need any help with your *{{loan_type}}* application?\n\n🚀 Our loan experts are ready to assist you right now!",
                        'buttons'  => [
                            ['id' => 'fu1_yes', 'text' => '✅ Yes, help me apply!'],
                            ['id' => 'fu1_no',  'text' => '⏰ Remind me later'],
                        ],
                        'nodeType' => 'send_message',
                        'label'    => 'Follow-up #1 (After 1 Hour)',
                        'desc'     => 'First gentle follow-up with CTA buttons',
                        'handles'  => ['target', 'source'],
                        'hasConfig' => true,
                    ],
                ],
            ],

            // ── N16: Delay 24 Hours ──────────────────────────────────────────
            [
                'id'       => 'loan_n16',
                'type'     => 'custom',
                'position' => ['x' => 5000, 'y' => 320],
                'data'     => [
                    'label'    => 'Wait — 24 Hours',
                    'desc'     => 'Pause 24 hours before second follow-up',
                    'type'     => 'delay',
                    'nodeType' => 'delay',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'delayvalue' => 86400,
                        'enabledDLY' => true,
                        'nodeType'   => 'delay',
                        'label'      => 'Wait — 24 Hours',
                        'desc'       => 'Pause 24 hours before second follow-up',
                        'handles'    => ['target', 'source'],
                        'hasConfig'  => true,
                    ],
                ],
            ],

            // ── N17: Follow-up #2 (24 hours) ─────────────────────────────────
            [
                'id'       => 'loan_n17',
                'type'     => 'custom',
                'position' => ['x' => 5360, 'y' => 320],
                'data'     => [
                    'label'    => 'Follow-up #2 (After 24 Hours)',
                    'desc'     => 'Second follow-up with personalised application summary',
                    'type'     => 'send_message',
                    'nodeType' => 'send_message',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'enabled'  => true,
                        'type'     => 'Simple text',
                        'content'  => "🌟 Hello *{{applicant_name}}*!\n\nOur loan expert is available to assist you with your *{{loan_type}}* application right now.\n\n📋 *Your Application Summary:*\n━━━━━━━━━━━━━━━━━━━━\n🏷️ Loan Type: {{loan_type}}\n💵 Amount: ₹{{loan_amount}}\n🏙️ City: {{city}}\n💼 Employment: {{employment_type}}\n━━━━━━━━━━━━━━━━━━━━\n\n⚡ Don't miss this — approval in just 48 hours!\n\n📞 Call us now: *1800-XXX-XXXX*\n💬 Or simply reply to continue your application.",
                        'nodeType' => 'send_message',
                        'label'    => 'Follow-up #2 (After 24 Hours)',
                        'desc'     => 'Second follow-up with personalised application summary',
                        'handles'  => ['target', 'source'],
                        'hasConfig' => true,
                    ],
                ],
            ],

            // ── N18: Final Confirmation ──────────────────────────────────────
            [
                'id'       => 'loan_n18',
                'type'     => 'custom',
                'position' => ['x' => 5720, 'y' => 320],
                'data'     => [
                    'label'    => 'Final Confirmation',
                    'desc'     => 'Thank user and confirm team follow-up',
                    'type'     => 'send_message',
                    'nodeType' => 'send_message',
                    'handles'  => ['target', 'source'],
                    'hasConfig' => true,
                    'config'   => [
                        'enabled'  => true,
                        'type'     => 'Simple text',
                        'content'  => "🎉 Thank you, *{{applicant_name}}*!\n\nYour loan application has been successfully registered with us.\n\n📋 *Application Confirmation:*\n━━━━━━━━━━━━━━━━━━━━\n✅ Applicant: {{applicant_name}}\n✅ Loan Type: {{loan_type}}\n✅ Amount: ₹{{loan_amount}}\n✅ City: {{city}}\n✅ Employment: {{employment_type}}\n✅ Status: *Under Review*\n━━━━━━━━━━━━━━━━━━━━\n\n⏱️ Our team will contact you within *24–48 business hours* on your registered mobile number.\n\n📞 Urgent queries: *1800-XXX-XXXX*\n🌐 Website: www.loanassist.in\n\n*We look forward to helping you achieve your financial goals!* 🙏",
                        'nodeType' => 'send_message',
                        'label'    => 'Final Confirmation',
                        'desc'     => 'Thank user and confirm team follow-up',
                        'handles'  => ['target', 'source'],
                        'hasConfig' => true,
                    ],
                ],
            ],

        ];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // EDGE DEFINITIONS
    // ─────────────────────────────────────────────────────────────────────────
    private function edges(): array
    {
        $blue = ['strokeWidth' => 2, 'stroke' => '#3b82f6'];
        $green = ['strokeWidth' => 2, 'stroke' => '#10b981'];
        $red   = ['strokeWidth' => 2, 'stroke' => '#ef4444'];

        return [
            // ── Main sequential path ─────────────────────────────────────────
            [
                'id' => 'loan_e1', 'source' => 'loan_n1', 'target' => 'loan_n2',
                'sourceHandle' => null, 'targetHandle' => null,
                'type' => 'default', 'style' => $blue,
            ],
            [
                'id' => 'loan_e2', 'source' => 'loan_n2', 'target' => 'loan_n3',
                'sourceHandle' => null, 'targetHandle' => null,
                'type' => 'default', 'style' => $blue,
            ],
            [
                'id' => 'loan_e3', 'source' => 'loan_n3', 'target' => 'loan_n4',
                'sourceHandle' => null, 'targetHandle' => null,
                'type' => 'default', 'style' => $blue,
            ],
            [
                'id' => 'loan_e4', 'source' => 'loan_n4', 'target' => 'loan_n5',
                'sourceHandle' => null, 'targetHandle' => null,
                'type' => 'default', 'style' => $blue,
            ],
            [
                'id' => 'loan_e5', 'source' => 'loan_n5', 'target' => 'loan_n6',
                'sourceHandle' => null, 'targetHandle' => null,
                'type' => 'default', 'style' => $blue,
            ],
            [
                'id' => 'loan_e6', 'source' => 'loan_n6', 'target' => 'loan_n7',
                'sourceHandle' => null, 'targetHandle' => null,
                'type' => 'default', 'style' => $blue,
            ],
            [
                'id' => 'loan_e7', 'source' => 'loan_n7', 'target' => 'loan_n8',
                'sourceHandle' => null, 'targetHandle' => null,
                'type' => 'default', 'style' => $blue,
            ],
            [
                'id' => 'loan_e8', 'source' => 'loan_n8', 'target' => 'loan_n9',
                'sourceHandle' => null, 'targetHandle' => null,
                'type' => 'default', 'style' => $blue,
            ],

            // ── Condition branches ───────────────────────────────────────────
            // Eligible path (condition true → source-0) → EMI Info
            [
                'id' => 'loan_e9', 'source' => 'loan_n9', 'target' => 'loan_n11',
                'sourceHandle' => 'source-0', 'targetHandle' => null,
                'type' => 'default', 'style' => $green, 'label' => '✓ Eligible',
            ],
            // Not eligible path (default → source-default) → Not Eligible msg
            [
                'id' => 'loan_e10', 'source' => 'loan_n9', 'target' => 'loan_n10',
                'sourceHandle' => 'source-default', 'targetHandle' => null,
                'type' => 'default', 'style' => $red, 'label' => '✗ Not Eligible',
            ],

            // ── Post-eligibility path ────────────────────────────────────────
            [
                'id' => 'loan_e11', 'source' => 'loan_n11', 'target' => 'loan_n12',
                'sourceHandle' => null, 'targetHandle' => null,
                'type' => 'default', 'style' => $blue,
            ],
            [
                'id' => 'loan_e12', 'source' => 'loan_n12', 'target' => 'loan_n13',
                'sourceHandle' => null, 'targetHandle' => null,
                'type' => 'default', 'style' => $blue,
            ],
            [
                'id' => 'loan_e13', 'source' => 'loan_n13', 'target' => 'loan_n14',
                'sourceHandle' => null, 'targetHandle' => null,
                'type' => 'default', 'style' => $blue,
            ],
            [
                'id' => 'loan_e14', 'source' => 'loan_n14', 'target' => 'loan_n15',
                'sourceHandle' => null, 'targetHandle' => null,
                'type' => 'default', 'style' => $blue,
            ],
            [
                'id' => 'loan_e15', 'source' => 'loan_n15', 'target' => 'loan_n16',
                'sourceHandle' => null, 'targetHandle' => null,
                'type' => 'default', 'style' => $blue,
            ],
            [
                'id' => 'loan_e16', 'source' => 'loan_n16', 'target' => 'loan_n17',
                'sourceHandle' => null, 'targetHandle' => null,
                'type' => 'default', 'style' => $blue,
            ],
            [
                'id' => 'loan_e17', 'source' => 'loan_n17', 'target' => 'loan_n18',
                'sourceHandle' => null, 'targetHandle' => null,
                'type' => 'default', 'style' => $blue,
            ],
        ];
    }
}
