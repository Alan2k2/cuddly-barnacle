<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IndustryWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['erp.workspace_key' => str_repeat('t', 32)]);
        $this->withToken(str_repeat('t', 32));
    }

    public function test_room_capacity_date_boundaries_and_cancellation_order(): void
    {
        $room = $this->draft('room', ['code' => 'ROOM-1', 'capacity' => 2]);
        $data = ['room' => strtolower($room['number']), 'guest_ref' => 'Guest-1', 'guests' => 2];
        $booking = $this->draft('room-booking', $data + ['check_in' => '2026-12-09', 'check_out' => '2026-12-11']);

        $this->submit($booking)->assertConflict();
        $this->submit($room)->assertOk();
        $this->postJson('/api/types/room-booking/documents', [
            'title' => 'Invalid booking',
            'custom_data' => $data + ['check_in' => '2026-12-09', 'check_out' => '2026-12-09'],
        ])->assertUnprocessable();
        $this->submit($booking)->assertOk();

        $overlap = $this->draft('room-booking', $data + ['check_in' => '2026-12-10', 'check_out' => '2026-12-12']);
        $overCapacity = $this->draft('room-booking', array_replace($data, [
            'guests' => 3, 'check_in' => '2026-12-11', 'check_out' => '2026-12-12',
        ]));
        $adjacent = $this->draft('room-booking', $data + ['check_in' => '2026-12-11', 'check_out' => '2026-12-12']);
        $this->submit($overlap)->assertConflict();
        $this->submit($overCapacity)->assertConflict();
        $this->submit($adjacent)->assertOk();
        $this->getJson('/api/documents?type=room-booking&status=1')->assertJsonPath('total', 2);

        $this->cancel($room)->assertConflict();
        $this->cancel($booking)->assertOk();
        $this->cancel($adjacent)->assertOk();
        $this->submit($overlap)->assertOk();
        $this->assertDatabaseCount('document_links', 3);
    }

    public function test_payments_reject_overpayment_and_reverse_ledger_on_cancellation(): void
    {
        $invoice = $this->draft('sales-invoice', ['customer' => 'Example', 'amount_cents' => 10000]);
        $this->submit($invoice)->assertOk();
        $data = ['invoice' => $invoice['number'], 'received_on' => '2026-12-01', 'reference' => 'RECEIPT-1'];
        $first = $this->draft('customer-payment', $data + ['amount_cents' => 7000]);
        $second = $this->draft('customer-payment', $data + ['amount_cents' => 4000]);
        $this->submit($first)->assertOk();
        $this->submit($second)->assertConflict();
        $this->cancel($invoice)->assertConflict();
        $this->assertDatabaseHas('ledger_entries', [
            'document_id' => $first['id'], 'account' => '1000 Cash', 'amount_cents' => 7000,
        ]);
        $this->assertDatabaseHas('ledger_entries', [
            'document_id' => $first['id'], 'account' => '1100 Accounts Receivable', 'amount_cents' => -7000,
        ]);
        $this->cancel($first)->assertOk();
        $this->submit($second)->assertOk();
        $this->assertDatabaseHas('ledger_entries', [
            'document_id' => $first['id'], 'account' => '1000 Cash', 'amount_cents' => -7000,
        ]);
    }

    public function test_enrollment_prevents_duplicate_pairs_and_wrong_link_types(): void
    {
        $student = $this->draft('student', ['external_id' => 'STUDENT-1', 'admitted_on' => '2026-12-01']);
        $course = $this->draft('course', ['code' => 'COURSE-1', 'term' => 'Winter']);
        $this->submit($student)->assertOk();
        $this->submit($course)->assertOk();
        $data = ['student' => $student['number'], 'course' => $course['number'], 'enrolled_on' => '2026-12-02'];
        $wrongType = $this->draft('enrollment', array_replace($data, ['course' => $student['number']]));
        $this->submit($wrongType)->assertConflict();
        $first = $this->draft('enrollment', $data);
        $duplicate = $this->draft('enrollment', $data);
        $this->submit($first)->assertOk();
        $this->submit($duplicate)->assertConflict();
        $this->cancel($first)->assertOk();
        $this->submit($duplicate)->assertOk();
    }

    private function draft(string $type, array $fields): array
    {
        return $this->postJson("/api/types/{$type}/documents", [
            'title' => 'Test '.$type, 'custom_data' => $fields,
        ])->assertCreated()->json();
    }

    private function submit(array $document)
    {
        return $this->postJson("/api/documents/{$document['id']}/submit");
    }

    private function cancel(array $document)
    {
        return $this->postJson("/api/documents/{$document['id']}/cancel");
    }
}
