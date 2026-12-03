jQuery(document).ready(function($) {
    // Initialize WordPress color picker on all .wp-color-picker fields
    if (typeof $.fn.wpColorPicker !== 'undefined') {
        $('.wp-color-picker').each(function() {
            var $field = $(this);
            // Only initialize if not already initialized
            if (!$field.hasClass('wp-color-picker-initialized')) {
                $field.wpColorPicker({
                    defaultColor: $field.data('default-color') || false,
                    change: function(event, ui) {
                        // Color changed - this is optional
                    },
                    clear: function() {
                        // Color cleared - this is optional
                    },
                    hide: true, // Hide picker after selection
                    palettes: true // Show color palettes
                });
                $field.addClass('wp-color-picker-initialized');
            }
        });
    } else {
        // Fallback: Wait for wp-color-picker to load
        var attempts = 0;
        var maxAttempts = 20;
        var checkInterval = setInterval(function() {
            attempts++;
            if (typeof $.fn.wpColorPicker !== 'undefined') {
                clearInterval(checkInterval);
                $('.wp-color-picker').wpColorPicker({
                    defaultColor: function() {
                        return $(this).data('default-color') || false;
                    },
                    hide: true,
                    palettes: true
                });
            } else if (attempts >= maxAttempts) {
                clearInterval(checkInterval);
                console.warn('WordPress color picker failed to load');
            }
        }, 100);
    }
});