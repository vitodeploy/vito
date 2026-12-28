<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

uses(RefreshDatabase::class);

function createFirstAdmin(string $password): string
{
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $password);
    rewind($stream);

    $input = new ArrayInput(['name' => 'Jane', 'email' => 'jane@example.com']);
    $input->setStream($stream);
    $output = new BufferedOutput;

    expect(Artisan::all()['user:create-first']->run($input, $output))->toBe(0);

    return $output->fetch();
}

test('a start creates nobody when a user exists', function () {
    $this->user->update(['is_admin' => false]);

    expect(createFirstAdmin('chosen-password'))->toBe('')
        ->and(User::query()->where('email', 'jane@example.com')->exists())->toBeFalse();
});

test('a new instance uses the chosen password and does not print it', function () {
    User::query()->delete();

    $output = createFirstAdmin(" chosen-password \n");

    $user = User::query()->sole();
    expect($user->email)->toBe('jane@example.com')
        ->and($user->is_admin)->toBeTrue()
        ->and(Hash::check(' chosen-password ', $user->password))->toBeTrue()
        ->and($output)->not->toContain('chosen-password');
});

test('a new instance without a safe password gets a random one and prints it', function (string $password) {
    User::query()->delete();

    preg_match('/Password: (\w{20})$/m', createFirstAdmin($password), $matches);

    $user = User::query()->sole();
    expect(Hash::check($matches[1], $user->password))->toBeTrue()
        ->and(Hash::check($password, $user->password))->toBeFalse();
})->with(['', ' ', 'password', "password\n"]);
