<?php

namespace Database\Seeders;

use App\Models\Testimonial;
use Illuminate\Database\Seeder;

/** FICTIONAL demo quotes (RULE-GEN-02). Replace with real, consented testimonials before launch. */
class TestimonialSeeder extends Seeder
{
    public function run(): void
    {
        $rows = [
            ['Aarav Mehta', 'patient', 'Video consultation', 'I could see open times before sending a request. On the day I joined straight from my dashboard, with no app to install.'],
            ['Dr. Kavita Rao', 'doctor', 'Cardiologist', 'My schedule and booked patients sit in one place. Reception handles the paperwork, so my time goes to consultations.'],
            ['Neha Kapoor', 'patient', 'In-person visit', 'The visit details were easy to find, and quoting my booking reference at the desk made check-in quick.'],
            ['Dr. Sanjay Iyer', 'doctor', 'Paediatrician', 'Prescriptions and follow-ups are recorded against the appointment, so I never hunt for a patient’s earlier visit.'],
            ['Rohan Verma', 'patient', 'Follow-up visit', 'Rescheduling took a minute, and I was told the cut-off time clearly before I confirmed.'],
            ['Dr. Meera Nair', 'doctor', 'Dermatologist', 'Patients arrive informed and on time. The booking reminders make a visible difference to no-shows.'],
        ];

        foreach ($rows as $i => [$name, $role, $title, $quote]) {
            Testimonial::updateOrCreate(
                ['author_name' => $name],
                ['author_role' => $role, 'author_title' => $title, 'quote' => $quote, 'is_published' => true, 'sort_order' => $i],
            );
        }
    }
}
