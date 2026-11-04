<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class DateValidationMessagesTest extends TestCase
{
    public function test_date_errors_show_the_display_format_for_all_fields_and_import_rows(): void
    {
        $validator = Validator::make([
            'departureDate' => '31/02/2026', 'returnDate' => 'wrong', 'date' => 'wrong',
            'rows' => [['requestedTravelDate' => 'wrong']],
        ], [
            'departureDate' => ['date_format:Y-m-d'], 'returnDate' => ['date_format:Y-m-d'],
            'date' => ['date_format:Y-m-d'], 'rows.*.requestedTravelDate' => ['date_format:d/m/Y'],
        ]);

        $this->assertTrue($validator->fails());
        foreach (['departureDate', 'returnDate', 'date', 'rows.0.requestedTravelDate'] as $field) {
            $this->assertStringContainsString('DD/MM/YYYY', $validator->errors()->first($field));
            $this->assertStringNotContainsString('Y-m-d', $validator->errors()->first($field));
        }
    }

    public function test_follow_up_errors_describe_both_date_and_date_time_formats(): void
    {
        $validator = Validator::make(['followUpAt' => 'wrong'], ['followUpAt' => ['date_format:d/m/Y,d/m/Y H:i']]);

        $this->assertStringContainsString('DD/MM/YYYY or DD/MM/YYYY HH:mm', $validator->errors()->first('followUpAt'));
    }

    public function test_message_formatting_preserves_validation_rules_and_custom_messages(): void
    {
        $this->assertTrue(Validator::make(['date' => '2026-11-04'], ['date' => ['date_format:Y-m-d']])->passes());
        $this->assertTrue(Validator::make(['date' => '04/11/2026'], ['date' => ['date_format:Y-m-d']])->fails());
        $this->assertTrue(Validator::make(['date' => '04/11/2026'], ['date' => ['date_format:d/m/Y']])->passes());
        $validator = Validator::make(['date' => 'wrong'], ['date' => ['date_format:Y-m-d']], ['date.date_format' => 'Enter a valid :attribute using :format.']);
        $this->assertSame('Enter a valid date using DD/MM/YYYY.', $validator->errors()->first('date'));
        $time = Validator::make(['time' => 'wrong'], ['time' => ['date_format:H:i']]);
        $this->assertStringContainsString('H:i', $time->errors()->first('time'));
    }
}
