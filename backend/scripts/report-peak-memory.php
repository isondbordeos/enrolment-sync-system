<?php

declare(strict_types=1);

register_shutdown_function(static function (): void {
    file_put_contents('php://stderr', sprintf("peak_memory_mb=%.1f\n", memory_get_peak_usage(true) / 1024 / 1024));
});
