<?php
namespace ACh\WPAccounts;

defined('ABSPATH') || exit;

/** Local appearance overrides and supported native global-style fallbacks. */
final class Appearance
{
    private static bool $applied = false;

    private static function color(mixed $value): string
    {
        return is_string($value) && preg_match('/\A#[0-9a-f]{6}\z/iD',$value) ? $value : '';
    }

    private static function foreground(string $hex): string
    {
        $channels = array_map(static function($offset) use($hex): float {
            $v = hexdec(substr($hex,$offset,2))/255;
            return $v<=0.04045 ? $v/12.92 : (($v+0.055)/1.055)**2.4;
        },[1,3,5]);
        return $channels[0]*0.2126+$channels[1]*0.7152+$channels[2]*0.0722 > 0.179 ? '#000000' : '#ffffff';
    }

    private static function preset(array $items,string $slug,string $key): mixed
    {
        foreach ($items as $item) {
            if (!is_array($item)) { continue; }
            if (($item['slug']??null)===$slug) { return $item[$key]??null; }
            if (($found=self::preset($item,$slug,$key))!==null) { return $found; }
        }
        return null;
    }

    /** Resolve WP's native typography, accepting only CSS font-family tokens. */
    private static function themeFont(): string
    {
        if (!function_exists('wp_get_global_styles')) { return ''; }
        $value=wp_get_global_styles(['typography','fontFamily']);
        if (is_string($value) && preg_match('/\A(?:var:preset\|font-family\||var\(--wp--preset--font-family--)([a-z0-9-]+)\)?\z/iD',$value,$m)) {
            $value=self::preset((array)wp_get_global_settings(['typography','fontFamilies']),$m[1],'fontFamily');
        }
        return is_string($value) && preg_match("/\A[\p{L}\p{N} ,_\-\x22\x27]+\z/uD",$value) ? $value : '';
    }

    /** Only an existing theme token or validated hex, never raw style text. */
    private static function themeColor(array $path): string
    {
        if (!function_exists('wp_get_global_styles')) { return ''; }
        $value = wp_get_global_styles($path);
        if ($color = self::color($value)) { return $color; }
        if (is_string($value) && preg_match('/\Avar:preset\|color\|([a-z0-9-]+)\z/iD',$value,$m) &&
            function_exists('wp_get_global_settings')) {
            return self::color(self::preset((array)wp_get_global_settings(['color','palette']),$m[1],'color'));
        }
        return '';
    }

    /** Use the same local attachment and URL contract on both surfaces. */
    private static function fontUrl(array $style): string
    {
        $url = $style['font_id'] ? wp_get_attachment_url($style['font_id']) : false;
        return is_string($url) && Frontend::localUrl($url,'')!=='' &&
            !preg_match('/[\x00-\x20<>"\x27()\\\\]/',$url) ? $url : '';
    }

    public static function preview(array $values): array
    {
        $style=Settings::previewAppearance($values);
        $id=self::logo($style);
        return [
            'logo'=>$id && wp_attachment_is_image($id) ? (wp_get_attachment_image_url($id,'medium') ?: '') : '',
            'font'=>self::fontUrl($style),
            'themeFont'=>self::themeFont(),
            'themeAccent'=>self::themeColor(['elements','button','color','background']),
            'themeBackground'=>self::themeColor(['color','background']),
        ];
    }

    public static function assets(): void
    {
        if (self::$applied) { return; }
        self::$applied = true;
        $style=Settings::appearance();
        $declarations=[];
        $standalone=[];
        $accent=self::color($style['accent']);
        if ($accent!=='') {
            $declarations[]='--ach-accent:'.$accent;
            $declarations[]='--ach-on-accent:'.self::foreground($accent);
        } elseif ($theme=self::themeColor(['elements','button','color','background'])) {
            $standalone[]='--ach-accent:'.$theme;
            $standalone[]='--ach-on-accent:'.self::foreground($theme);
        }
        $textAccent=$accent ?: self::themeColor(['elements','link','color','text']);
        if ($textAccent!=='') { $declarations[]='--ach-text-accent:'.$textAccent; }
        $background=self::color($style['background']);
        if ($background!=='' || ($background=self::themeColor(['color','background']))) {
            $standalone[]='--ach-page:'.$background;
        }
        if ($style['radius']!==null) { $declarations[]='--ach-radius:'.(int)$style['radius'].'px'; }
        $fontCss='';
        if ($url=self::fontUrl($style)) {
            $fontCss='@font-face{font-family:ACHAccountLocal;src:url("'.$url.'");font-display:swap;}';
            $declarations[]='--ach-font:ACHAccountLocal,system-ui,sans-serif';
        }
        $themeFont=$fontCss==='' ? self::themeFont() : '';
        // Explicit owner palette wins native theme interaction selectors too.
        // Only these selected component properties are important, never a
        // global reset. Keep foreground/background contrast in every state.
        $primary='.ach-accounts .ach-accounts-primary';
        $primaryCss=$accent!=='' ?
            $primary.'{background-color:var(--ach-accent)!important;background-image:none!important;color:var(--ach-on-accent)!important;'.
                'border:1px solid color-mix(in srgb,var(--ach-on-accent) 60%,var(--ach-accent))!important;filter:none!important;opacity:1!important;}'.
            $primary.':hover:not(:disabled){border-color:currentColor!important;}'.
            $primary.':active:not(:disabled):not(:focus-visible){box-shadow:inset 0 0 0 2px currentColor;}'.
            $primary.':disabled{border-style:dashed!important;}' : '';
        if ($style['radius']!==null) {
            $primaryCss.=$primary.'{border-radius:var(--ach-radius)!important;}';
        }
        if ($declarations || $standalone || $fontCss || $themeFont!=='') {
            wp_add_inline_style('ach-wp-accounts',$fontCss.
                ($declarations ? '.ach-auth-body,.ach-accounts{'.implode(';',$declarations).'}' : '').
                ($textAccent!=='' ? '.ach-accounts-dialog,[data-ach-embedded]{--ach-text-accent:'.$textAccent.';}' : '').
                ($standalone ? '.ach-auth-body{'.implode(';',$standalone).'}' : '').
                $primaryCss.
                ($fontCss!=='' ? '.ach-auth-body,.ach-accounts{font-family:var(--ach-font);}' : ($themeFont!=='' ? 'html.ach-auth-document{font-family:'.$themeFont.';}' : '')));
        }
    }

    public static function logo(?array $style = null): int
    {
        $style??=Settings::appearance();
        return match($style['logo_mode']) {
            'name'=>0,
            'custom'=>$style['logo_id'],
            default=>(int)get_theme_mod('custom_logo'),
        };
    }
}
