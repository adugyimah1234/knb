<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $now = now();
        $templates = [
            [
                'code' => 'marketplace_order_created',
                'name' => 'Website order received',
                'channel' => 'sms',
                'subject' => null,
                'body' => 'Hi {customer_name}, we received order {sale_number} for {currency} {total}. We will update you when it is ready.',
                'variables' => json_encode(['customer_name', 'sale_number', 'currency', 'total']),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'marketplace_order_created',
                'name' => 'Website order received',
                'channel' => 'email',
                'subject' => 'We received order {sale_number}',
                'body' => "Hello {customer_name},\n\nThank you for shopping with us. We have received your order {sale_number}, totalling {currency} {total}. We will notify you when it is ready for delivery.\n\nThank you,\nYour store team",
                'variables' => json_encode(['customer_name', 'sale_number', 'currency', 'total']),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'payment_confirmed',
                'name' => 'Payment confirmed',
                'channel' => 'sms',
                'subject' => null,
                'body' => 'Hi {customer_name}, payment for order {sale_number} ({currency} {total}) is confirmed. Thank you.',
                'variables' => json_encode(['customer_name', 'sale_number', 'currency', 'total']),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'payment_confirmed',
                'name' => 'Payment confirmed',
                'channel' => 'email',
                'subject' => 'Payment confirmed for order {sale_number}',
                'body' => "Hello {customer_name},\n\nWe have confirmed your payment of {currency} {total} for order {sale_number}. Thank you for your purchase.\n\nYour store team",
                'variables' => json_encode(['customer_name', 'sale_number', 'currency', 'total']),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'delivery_packed',
                'name' => 'Order packed',
                'channel' => 'sms',
                'subject' => null,
                'body' => 'Hi {customer_name}, order {sale_number} is packed. Current status: {delivery_status}.',
                'variables' => json_encode(['customer_name', 'sale_number', 'delivery_status']),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'delivery_packed',
                'name' => 'Order packed',
                'channel' => 'email',
                'subject' => 'Your order {sale_number} is packed',
                'body' => "Hello {customer_name},\n\nYour order {sale_number} has been packed and is being prepared for delivery. Current status: {delivery_status}.\n\nWe will keep you updated.\n\nYour store team",
                'variables' => json_encode(['customer_name', 'sale_number', 'delivery_status']),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'delivery_out_for_delivery',
                'name' => 'Order out for delivery',
                'channel' => 'sms',
                'subject' => null,
                'body' => 'Hi {customer_name}, order {sale_number} is out for delivery. Current status: {delivery_status}.',
                'variables' => json_encode(['customer_name', 'sale_number', 'delivery_status']),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'delivery_out_for_delivery',
                'name' => 'Order out for delivery',
                'channel' => 'email',
                'subject' => 'Your order {sale_number} is on its way',
                'body' => "Hello {customer_name},\n\nYour order {sale_number} is out for delivery. Current status: {delivery_status}.\n\nThank you for shopping with us.\n\nYour store team",
                'variables' => json_encode(['customer_name', 'sale_number', 'delivery_status']),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'delivery_delivered',
                'name' => 'Order delivered',
                'channel' => 'sms',
                'subject' => null,
                'body' => 'Hi {customer_name}, order {sale_number} has been delivered. Thank you for shopping with us!',
                'variables' => json_encode(['customer_name', 'sale_number']),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'code' => 'delivery_delivered',
                'name' => 'Order delivered',
                'channel' => 'email',
                'subject' => 'Order {sale_number} has been delivered',
                'body' => "Hello {customer_name},\n\nYour order {sale_number} has been delivered. We hope you enjoy your purchase, and we look forward to serving you again.\n\nThank you,\nYour store team",
                'variables' => json_encode(['customer_name', 'sale_number']),
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ];

        DB::table('notification_templates')->insertOrIgnore($templates);
    }

    public function down(): void
    {
        // Keep templates because administrators may have edited them after migration.
    }
};
