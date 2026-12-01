<?php

// Copyright (c) ppy Pty Ltd <contact@ppy.sh>. Licensed under the GNU Affero General Public License v3.0.
// See the LICENCE file in the repository root for full licence text.

return [
    'box' => [
        'sent' => 'We sent a code to :mail. Enter it to confirm this device for your account.',
        'title' => 'Confirm this device for your account',
        'verifying' => 'Checking...',
        'issuing' => 'Issuing new code...',

        'info' => [
            'check_spam' => "Make sure to check your spam folder if you can't find the email.",
            'recover' => "If you can't access your email or have forgotten what you used, please follow the :link.",
            'recover_link' => 'email recovery process here',
            'reissue' => 'You can also :reissue_link or :logout_link.',
            'reissue_link' => 'request another code',
            'logout_link' => 'sign out',
        ],
    ],

    'box_totp' => [
        'heading' => 'Please enter the code from your authenticator app.',

        'info' => [
            'logout' => [
                '_' => 'You can also :link.',
                'link' => 'sign out',
            ],
            'mail_fallback' => [
                '_' => 'If you can\'t access your app, :link.',
                'link' => 'you can confirm it by email instead',
            ],
        ],
    ],

    'errors' => [
        'expired' => 'That code expired. We sent you a new one.',
        'incorrect_key' => 'That code isn\'t right.',
        'retries_exceeded' => 'That code isn\'t right, and that was the last try. We sent you a new one.',
        'reissued' => 'We sent you a new code.',
        'totp_used_key' => 'That code was already used. Wait for the next one.',
        'totp_gone' => 'Your authenticator app was removed, so we sent the code by email instead.',
        'unknown' => 'Something went wrong. We sent you a new code.',
    ],
];
