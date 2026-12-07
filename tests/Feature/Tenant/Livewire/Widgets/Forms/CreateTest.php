<?php

declare(strict_types=1);

namespace Tests\Feature\Tenant\Livewire\Widgets\Forms;

use App\Events\Automations\RecordCreated;
use App\Livewire\Widgets\Forms\Create;
use App\Models\Enums\FieldType;
use App\Models\Field;
use App\Models\Form;
use App\Models\Submission;
use Illuminate\Support\Facades\Event;
use Livewire\Livewire;
use Tests\Feature\Tenant\TenantTestCase;

class CreateTest extends TenantTestCase
{
    public function test_a_form_with_no_fields_renders(): void
    {
        $form = Form::factory()->createQuietly([
            'name' => 'Leave Request',
            'description' => 'Request time away.',
            'instructions' => 'Submit one request per absence.',
            'success_message' => 'Request received. <strong>Thank you</strong>',
        ]);

        Livewire::test(Create::class, ['record' => $form->getKey()])
            ->assertOk()
            ->assertSee('Leave Request')
            ->assertSee('Submit one request per absence.')
            ->assertSee('There are no custom fields assigned to this resource.')
            ->assertDontSee('Request received. <strong>Thank you</strong>');
    }

    public function test_a_form_with_fields_renders(): void
    {
        $form = Form::factory()->createQuietly([
            'name' => 'Contact Card',
            'description' => 'How to reach you.',
            'instructions' => 'Use your duty phone.',
            'success_message' => 'Card saved.',
        ]);
        $field = Field::factory()->createQuietly([
            'name' => 'Call Sign',
            'key' => 'call_sign',
            'type' => FieldType::FIELD_TEXT,
            'required' => false,
            'hidden' => false,
        ]);
        $form->fields()->attach($field, ['order' => 1]);

        Livewire::test(Create::class, ['record' => $form->getKey()])
            ->assertOk()
            ->assertSee('Contact Card')
            ->assertSee('Call Sign')
            ->assertDontSee('There are no custom fields assigned to this resource.');
    }

    public function test_submitting_shows_the_success_message_as_escaped_text(): void
    {
        $form = Form::factory()->createQuietly([
            'name' => 'Leave Request',
            'description' => 'Request time away.',
            'instructions' => 'Submit one request per absence.',
            'success_message' => 'Request received. <strong>Thank you</strong>',
        ]);

        Event::fake([RecordCreated::class]);

        Livewire::test(Create::class, ['record' => $form->getKey()])
            ->call('submitForm')
            ->assertOk()
            ->assertSee('Request received. <strong>Thank you</strong>')
            ->assertSee('text-green-600', false)
            ->assertDontSee('<strong>Thank you</strong>', false);

        $this->assertTrue(Submission::query()->where('form_id', $form->getKey())->exists());
    }

    public function test_submitting_a_form_with_fields_stores_the_answers(): void
    {
        $form = Form::factory()->createQuietly([
            'name' => 'Contact Card',
            'description' => 'How to reach you.',
            'instructions' => 'Use your duty phone.',
            'success_message' => 'Card saved.',
        ]);
        $field = Field::factory()->createQuietly([
            'name' => 'Call Sign',
            'key' => 'call_sign',
            'type' => FieldType::FIELD_TEXT,
            'required' => false,
            'hidden' => false,
        ]);
        $form->fields()->attach($field, ['order' => 1]);

        Event::fake([RecordCreated::class]);

        Livewire::test(Create::class, ['record' => $form->getKey()])
            ->fillForm([
                'data' => [
                    'call_sign' => 'Viper',
                ],
            ])
            ->call('submitForm')
            ->assertOk()
            ->assertSee('Card saved.');

        $submission = Submission::query()->where('form_id', $form->getKey())->first();

        $this->assertInstanceOf(Submission::class, $submission);
        $this->assertSame('Viper', $submission->getAttribute('call_sign'));
    }
}
