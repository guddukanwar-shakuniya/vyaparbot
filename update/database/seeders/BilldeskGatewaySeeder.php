<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class BilldeskGatewaySeeder extends Seeder
{
    public function run()
    {
        DB::table('payment_gateways')->updateOrInsert(
            ['gateway_name' => 'billdesk'],
            [
                'values' => json_encode([
                    'client_id' => 'bduat2k526',          // BillDesk test client ID (was shakuniyasj - WRONG)
                    'key_id' => 'l6SVGjSf5Gun',          // Keep existing
                    'shared_key' => 'apLkPDnO9NYf',      // BillDesk test shared secret (was 17mAMIqwOBvS9YIQEzeP7VStbgvXUuWK - WRONG)
                    'signing_key' => 'z1XIAONLs2YecHz1CYiVlysiJzVzT6h8',  // Already correct
                    'merchant_id' => 'BDUAT2K526',       // BillDesk test merchant ID (was shakuniyasj - WRONG)
                    'environment' => 'sandbox',          // Correct for UAT
                ]),
                'status' => 1,
                'updated_at' => now(),
            ]
        );
        
        echo "✓ BillDesk gateway configured with TEST credentials!\n";
    }
}
