<?php

namespace App\Actions\Redirect;

use App\Enums\RedirectStatus;
use App\Jobs\Redirect\CreateJob;
use App\Models\Redirect;
use App\Models\Site;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class CreateRedirect
{
    /**
     * @param  array<string, mixed>  $input
     */
    public function create(Site $site, array $input): Redirect
    {
        $this->validate($site, $input);

        $redirect = new Redirect;

        $redirect->site_id = $site->id;
        $redirect->from = $input['from'];
        $redirect->to = $input['to'];
        $redirect->mode = $input['mode'];
        $redirect->websocket = ((int) $input['mode'] === Redirect::MODE_PROXY) && ($input['websocket'] ?? false);
        $redirect->status = RedirectStatus::CREATING;
        $redirect->save();

        dispatch(new CreateJob($site, $redirect))->onQueue('ssh');

        return $redirect->refresh();
    }

    private function validate(Site $site, array $input): void
    {
        $rules = [
            'from' => [
                'required',
                'string',
                'max:255',
                'not_regex:/^http(s)?:\/\//',
                'not_regex:'.Redirect::FROM_FORBIDDEN_PATTERN,
                'not_regex:'.Redirect::FROM_WHITESPACE_PATTERN,
                Rule::when((int) ($input['mode'] ?? 0) !== Redirect::MODE_PROXY, 'not_regex:'.Redirect::LOCATION_MODIFIER_PATTERN),
                Rule::unique('redirects', 'from')->where('site_id', $site->id),
            ],
            'to' => [
                'required',
                'url:http,https',
                'not_regex:'.Redirect::TO_FORBIDDEN_PATTERN,
            ],
            'mode' => [
                'required',
                'integer',
                Rule::in([
                    301,
                    302,
                    307,
                    308,
                    Redirect::MODE_PROXY,
                ]),
            ],
            'websocket' => [
                'nullable',
                'boolean',
            ],
        ];

        Validator::make($input, $rules)->validate();
    }
}
