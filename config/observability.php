<?php

return [
    // One query slower than this goes to the slow_queries log.
    'slow_query_ms' => 500,

    // So does a request or job whose queries add up to more than this.
    'slow_request_db_ms' => 2000,
];
