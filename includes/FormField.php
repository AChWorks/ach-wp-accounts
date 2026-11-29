<?php
namespace ACh\WPAccounts;

defined('ABSPATH') || exit;

/** Shared labelled fields for the plugin-owned account forms, not native host fields. */
final class FormField
{
    public static function render(string $id,string $label,array $attributes,string $role='text',bool $visibility=false): string
    {
        $attributes=['id'=>$id]+$attributes;
        // A blank native placeholder provides the CSS empty-value state. The real label remains the accessible name.
        $attributes['placeholder']=' ';
        if (in_array($role,['mobile','email','code'],true)) {
            $attributes['dir']='ltr';
        } elseif (in_array($role,['identifier','name','password'],true)) {
            $attributes['dir']='auto';
        }
        $input='';
        foreach ($attributes as $name=>$value) {
            if ($value===false || $value===null) { continue; }
            $input.=' '.esc_attr($name).($value===true?'':'="'.esc_attr((string)$value).'"');
        }
        $html='<div class="ach-field-slot"><fieldset role="presentation" class="ach-field" data-ach-field-role="'.esc_attr($role).'">';
        $html.='<legend><label for="'.esc_attr($id).'">'.esc_html($label).'</label></legend><input'.$input.'>';
        if ($visibility) {
            $labelShow=__('Show password','ach-wp-accounts');
            $labelHide=__('Hide password','ach-wp-accounts');
            $html.='<button type="button" class="ach-field-eye" data-ach-password-visibility="'.esc_attr($id).'"'.
                (isset($attributes['data-ach-password'])?' data-ach-toggle-password':'').
                ' data-ach-show-label="'.esc_attr($labelShow).'" data-ach-hide-label="'.esc_attr($labelHide).'"'.
                ' aria-controls="'.esc_attr($id).'" aria-label="'.esc_attr($labelShow).'" aria-pressed="false" hidden>'.
                '<svg class="ach-eye-show" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>'.
                '<svg class="ach-eye-hide" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M3 3l18 18M10 5.2A12 12 0 0 1 12 5c6.5 0 10 7 10 7a15 15 0 0 1-2.8 3.6M6 6.5C3.4 8.6 2 12 2 12s3.5 7 10 7c1.4 0 2.7-.3 3.8-.8M10 10a3 3 0 0 0 4 4"/></svg></button>';
        }
        return $html.'</fieldset></div>';
    }
}
