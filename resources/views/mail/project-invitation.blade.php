@component('mail::message')
# {{ __('You\'ve been invited') }}

{{ __('You have been invited to collaborate on the :project project in Vito.', ['project' => $project->name]) }}

{{ __('This invitation gives access to the project only. It does not create a Vito account. To join:') }}

1. {{ __('Sign in to Vito with this email address. If you don\'t have an account yet, ask a Vito admin to create one for this email.') }}
2. {{ __('Click the button below and accept the invitation.') }}

@component('mail::button', ['url' => $acceptUrl, 'color' => 'primary'])
{{ __('Accept invitation') }}
@endcomponent

@slot('subcopy')
{{ __('If you did not expect to receive an invitation to this project, you may safely discard this email.') }}
@endslot
@endcomponent
