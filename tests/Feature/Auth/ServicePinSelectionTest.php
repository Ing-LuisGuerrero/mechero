<?php

use App\Rules\ServicePinSelection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;

beforeEach(function () {
    Route::middleware('web')->post('_test/service-pin', function (Request $request) {
        $request->validate(['service_pin' => ServicePinSelection::rules()]);

        return response()->noContent();
    });
});

it('preserves leading zeros and allows repeated blocks, partial sequences and wraparound', function (string $pin) {
    $input = ['service_pin' => $pin, 'service_pin_confirmation' => $pin];
    $validated = Validator::make($input, ['service_pin' => ServicePinSelection::rules()])->validated();

    expect($validated)->toBe(['service_pin' => $pin]);
})->with(['047293', '047204', '121212', '123123', '789012', '210987', '123457', '987650', '000001']);

it('explains both prohibited patterns without repeating the chosen PIN', function (string $pin) {
    $response = $this->postJson('/_test/service-pin', ['service_pin' => $pin, 'service_pin_confirmation' => $pin]);

    $response->assertUnprocessable()->assertJsonValidationErrors([
        'service_pin' => 'Avoid six identical digits or a straight ascending or descending sequence.',
    ])->assertDontSee($pin);
})->with(['000000', '777777', '999999', '012345', '123456', '456789', '987654', '654321', '543210']);

it('requires exactly six digits and matching confirmation without flashing either entry', function (array $input) {
    $this->post('/_test/service-pin', $input + ['other' => 'preserved'])
        ->assertSessionHasErrors('service_pin')->assertSessionHas('_old_input', ['other' => 'preserved']);
})->with([
    'missing PIN' => [[]],
    'five digits' => [['service_pin' => '04729', 'service_pin_confirmation' => '04729']],
    'seven digits' => [['service_pin' => '0472930', 'service_pin_confirmation' => '0472930']],
    'letter' => [['service_pin' => '04729a', 'service_pin_confirmation' => '04729a']],
    'integer' => [['service_pin' => 147293, 'service_pin_confirmation' => 147293]],
    'surrounding spaces' => [['service_pin' => ' 047293 ', 'service_pin_confirmation' => ' 047293 ']],
    'missing confirmation' => [['service_pin' => '047293']],
    'different confirmation' => [['service_pin' => '047293', 'service_pin_confirmation' => '047294']],
    'confirmation newline' => [['service_pin' => '047293', 'service_pin_confirmation' => "047293\n"]],
]);
