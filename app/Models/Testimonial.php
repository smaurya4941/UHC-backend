<?php

namespace App\Models;

use App\Enums\TestimonialRole;
use Illuminate\Database\Eloquent\Model;

/** Short quote from a patient or doctor, shown on the home page once an admin publishes it. */
class Testimonial extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['author_role' => TestimonialRole::class, 'is_published' => 'boolean', 'sort_order' => 'integer'];
    }

    /** Public shape: no internal fields. */
    public function toPublic(): array
    {
        return [
            'id' => (string) $this->id,
            'author_name' => $this->author_name,
            'author_role' => $this->author_role->value,
            'author_title' => $this->author_title,
            'quote' => $this->quote,
        ];
    }

    public function toAdmin(): array
    {
        return $this->toPublic() + [
            'is_published' => $this->is_published,
            'sort_order' => $this->sort_order,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
