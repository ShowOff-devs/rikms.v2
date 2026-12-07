<?php

return [
    'qpdf_binary' => env('QPDF_BINARY', 'qpdf'),
    'temp_directory' => storage_path('app/pdf-watermarks'),
];
