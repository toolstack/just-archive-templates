jQuery(document).ready(function($) {
    var edit_fields = [
        'just_archive_templates_template_before',
        'just_archive_templates_template',
        'just_archive_templates_template_after',
        'just_archive_templates_css'
    ];

    $.each(edit_fields, function(index, editor_field_id) {
        editor_object = $(editor_field_id + "_editor");
        if( typeof editor_object === 'object' && editor_object.length > 0 ) {
            var editor = ace.edit(editor_field_id + "_editor");
            var textarea = $('#' + editor_field_id).hide();
            var mode = 'html';

            if (textarea.data('mode')) {
                mode = textarea.data('mode');
            };

            // fix console deprecation warning
            editor.$blockScrolling = Infinity;

            editor.getSession().setValue(textarea.val());
            editor.getSession().on('change', function(){
                textarea.val(editor.getSession().getValue());
            });

            editor.setTheme("ace/theme/chrome");
            editor.getSession().setMode("ace/mode/" + mode);
            editor.session.setUseWorker(false); // disable warnings/errors
        }
    });

    highligh_background_color =  $('a.wp-menu-open').css("background-color");
    highligh_foreground_color =  $('a.wp-menu-open').css("color");
    $('.postbox').children('h3').each(function() {
        $(this).css('background-color', highligh_background_color);
        $(this).css('color', highligh_foreground_color);
    });

});
