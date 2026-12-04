<?php
declare(strict_types=1);

class View
{
    /** Render app/views/{$template}.php di dalam layout app/views/layout.php. */
    public static function render(string $template, array $data = [], ?string $layout = 'layout'): void
    {
        $html = self::capture($template, $data);
        if ($layout === null) {
            echo $html;
            return;
        }
        $layoutData = $data;
        $layoutData['content'] = $html;
        echo self::capture($layout, $layoutData);
    }

    /** Render satu file view dan kembalikan HTML-nya sebagai string (dipakai layout & partial). */
    public static function capture(string $template, array $data = []): string
    {
        $file = BASE_DIR . '/app/views/' . $template . '.php';
        if (!file_exists($file)) {
            throw new RuntimeException("View tidak ditemukan: {$template}");
        }
        extract($data, EXTR_SKIP);
        ob_start();
        include $file;
        return ob_get_clean();
    }

    public static function partial(string $template, array $data = []): void
    {
        echo self::capture($template, $data);
    }
}
