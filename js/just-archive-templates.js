(function($) {
    "use strict";

    function updateURLParameter(url, param, paramVal) {
        var TheAnchor = null;
        var newAdditionalURL = "";
        var tempArray = url.split("?");
        var baseURL = tempArray[0];
        var additionalURL = tempArray[1];
        var temp = "";

        if (additionalURL)
        {
            var tmpAnchor = additionalURL.split("#");
            var TheParams = tmpAnchor[0];
                TheAnchor = tmpAnchor[1];
            if(TheAnchor)
                additionalURL = TheParams;

            tempArray = additionalURL.split("&");

            for (var i=0; i<tempArray.length; i++)
            {
                if(tempArray[i].split('=')[0] != param)
                {
                    newAdditionalURL += temp + tempArray[i];
                    temp = "&";
                }
            }
        }
        else
        {
            var tmpAnchor = baseURL.split("#");
            var TheParams = tmpAnchor[0];
                TheAnchor  = tmpAnchor[1];

            if(TheParams)
                baseURL = TheParams;
        }

        if(TheAnchor)
            paramVal += "#" + TheAnchor;

        var rows_txt = temp + "" + param + "=" + paramVal;
        return baseURL + "?" + newAdditionalURL + rows_txt;
    }

    function handle_pagination_click(e) {
        e.preventDefault();

        var page = $(this).data('page');
        var old_wrapper = $(".just_archive_templates_wrapper");
        var nonce_wrapper = $("#_just_archive_templates_nonce")
        var nonce = nonce_wrapper.attr('value');

        old_wrapper.addClass('just-archive-templates-loading');

        $.get(
            just_archive_templates.ajaxurl,
            {
                action: 'just_archive_templates_paginate',
                just_archive_templates_page: page,
                shortcode_attributes: just_archive_templates_shortcode_attributes,
                wp_nonce: nonce
            },
            function (response) {
                var new_wrapper = $(response).find('.just_archive_templates_wrapper');

                $(new_wrapper).replaceAll(old_wrapper);

                // update URL
                if (window.history && window.history.replaceState) {
                    window.history.replaceState({} , '', updateURLParameter(window.location.href, 'just_archive_templates_page', page));
                }
            }
        )
    }

    $(document).on('click', '.just_archive_templates_wrapper .just-archive-templates-pagination-item a', handle_pagination_click);

})(jQuery);
