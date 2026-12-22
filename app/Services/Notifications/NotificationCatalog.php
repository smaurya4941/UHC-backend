<?php

namespace App\Services\Notifications;

/**
 * Wording of every notification. Titles and bodies name the event and the appointment reference only:
 * never a meeting URL, prescription content, reason for visit, password or token (FR-NOT-003).
 * Email carries the same text plus a pointer to the signed-in page.
 */
class NotificationCatalog
{
    private const TEXT = [
        'appointment.created' => ['New appointment request', 'Appointment {ref} is waiting for confirmation.'],
        'appointment.requested' => ['New appointment request', 'Appointment {ref} is paid and waiting for the doctor to accept it.'],
        'appointment.confirmed' => ['Appointment confirmed', 'Appointment {ref} is confirmed.'],
        'appointment.rejected' => ['Appointment declined', 'Appointment {ref} could not be accepted.'],
        'appointment.cancelled' => ['Appointment cancelled', 'Appointment {ref} was cancelled.'],
        'appointment.expired' => ['Request expired', 'Appointment request {ref} expired without a response.'],
        'appointment.no_show' => ['Marked as missed', 'Appointment {ref} was recorded as missed.'],
        'appointment.reschedule_requested' => ['New time requested', 'A new time was requested for appointment {ref}.'],
        'appointment.rescheduled' => ['Appointment moved', 'Appointment {ref} has a new time.'],
        'appointment.reschedule_rejected' => ['New time declined', 'The new time requested for {ref} was declined.'],
        'appointment.reschedule_withdrawn' => ['New time request withdrawn', 'The request to move {ref} was withdrawn.'],
        'meeting_link.set' => ['Video link added', 'The doctor added the video link for appointment {ref}. Open the appointment shortly before it starts.'],
        'meeting_link.updated' => ['Video link updated', 'The video link for appointment {ref} was updated.'],
        'meeting_link.missing' => ['Video link missing', 'Appointment {ref} starts soon and has no video link yet.'],
        'prescription.uploaded' => ['Prescription available', 'A prescription for appointment {ref} is ready in your account.'],
        'prescription.corrected' => ['Prescription updated', 'A corrected prescription for appointment {ref} is ready in your account.'],
        'payment.received_online' => ['Payment received', 'We received your online payment for appointment {ref}.'],
        'payment.needs_attention' => ['Payment needs attention', 'An online payment for {ref} is for a booking that is not going ahead. Check it in Payments.'],
        'payment.recorded' => ['Payment recorded', 'A payment for appointment {ref} was recorded.'],
        'payment.reversed' => ['Payment entry reversed', 'The payment entry for appointment {ref} was reversed.'],
        'payment.refunded' => ['Payment refunded', 'The payment for appointment {ref} was refunded.'],
        'enquiry.new' => ['New rental enquiry', 'A new rental enquiry ({ref}) needs a first reply.'],
        'contact.message_received' => ['New contact message', 'A new contact-us message ({ref}) is waiting for a reply.'],
        'rental.expiry_reminder' => ['Tenancy ending soon', 'A tenancy ({ref}) is ending soon.'],
    ];

    /** @return array{0: string, 1: string} title and body */
    public static function text(string $event, ?string $ref): array
    {
        [$title, $body] = self::TEXT[$event] ?? ['Update', 'There is an update on {ref}. Please sign in to see it.'];

        return [$title, str_replace('{ref}', $ref ?? 'your account', $body)];
    }

    /** In-app path for the recipient: depends on who they are, not on the event. */
    public static function link(string $event, ?string $ref, bool $isPatient, bool $isDoctor, bool $isAdmin, ?string $subject): ?string
    {
        if (str_starts_with($event, 'contact.')) {
            return '/admin/contact';
        }
        if (str_starts_with($event, 'enquiry.') || str_starts_with($event, 'rental.')) {
            return str_starts_with($event, 'enquiry.') ? '/admin/enquiries' : '/admin/allocations';
        }
        if ($ref === null) {
            return null;
        }
        $base = $isPatient ? '/dashboard' : ($isDoctor ? '/doctor' : ($isAdmin ? '/admin' : '/reception'));

        return $base.'/appointments/'.$ref;
    }
}
