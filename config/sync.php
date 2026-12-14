<?php

return [
    // Requests from one inspector are handled one at a time.
    'lock_wait_seconds' => 10,

    // The same statement from the same inspector inside this window is a resend.
    'repeat_window_hours' => 24,
];
