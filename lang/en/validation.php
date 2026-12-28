<?php

// Publish to change them: php artisan vendor:publish --tag=email-validation-lang
return [
    'invalid' => 'The :attribute cannot receive email. Please check it for typos.',
    'disposable' => 'Please use a permanent email address for the :attribute, not a disposable one.',
    'catch_all' => 'We could not confirm that the :attribute can receive email. Please use another address.',
    'unknown' => 'We could not confirm that the :attribute can receive email. Please try again or use another address.',
    'unavailable' => 'We could not check the :attribute right now. Please try again in a moment.',
];
