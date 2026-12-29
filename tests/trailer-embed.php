<?php
/** Isolated test for the trailer embed URL; run: php tests/trailer-embed.php */
namespace {
    define('ABSPATH', __DIR__);
    function wp_parse_url($url, $component = -1) { return parse_url($url, $component); }
    require __DIR__ . '/../plugin/studiahub-lms-connector/includes/class-render-guard.php';
    require __DIR__ . '/../plugin/studiahub-lms-connector/includes/class-shortcode-coursepage.php';

    $failures = [];
    $checks = 0;
    function check($condition, $message) {
        global $checks, $failures;
        $checks++;
        if (!$condition) $failures[] = $message;
    }
    $parse = static fn(string $url) => \SLC\Shortcode_CoursePage::parse_trailer_public($url);

    // DynTube: the player only autoplays with `autoplay=true` (not `=1`). Without it
    // the facade's play click loads a second DynTube play button.
    $dt = $parse('https://videos.dyntube.com/iframes/7XNWBF8IfkqUCTIC3Tc4w');
    check($dt !== null && $dt['embed'] === 'https://videos.dyntube.com/iframes/7XNWBF8IfkqUCTIC3Tc4w?autoplay=true', 'DynTube embed adds autoplay=true');
    check($dt !== null && $dt['provider'] === 'dyntube', 'DynTube provider is detected');

    $dtq = $parse('https://videos.dyntube.com/iframes/abc123?start=10');
    check($dtq !== null && $dtq['embed'] === 'https://videos.dyntube.com/iframes/abc123?start=10&autoplay=true', 'DynTube keeps existing query params');

    // Previous behavior still holds.
    $yt = $parse('https://youtu.be/dQw4w9WgXcQ');
    check($yt !== null && $yt['embed'] === 'https://www.youtube.com/embed/dQw4w9WgXcQ?autoplay=1&rel=0', 'YouTube embed unchanged');
    $vm = $parse('https://vimeo.com/123456789');
    check($vm !== null && $vm['embed'] === 'https://player.vimeo.com/video/123456789?autoplay=1', 'Vimeo embed unchanged');
    $gen = $parse('https://example.com/player/1');
    check($gen !== null && $gen['embed'] === 'https://example.com/player/1' && $gen['provider'] === 'generic', 'Generic embed unchanged');
    check($parse('javascript:alert(1)') === null, 'Non-http URL is rejected');

    if ($failures) {
        fwrite(STDERR, implode("\n", $failures) . "\n");
        exit(1);
    }
    echo "OK ({$checks} checks)\n";
}
