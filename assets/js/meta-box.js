(function ($) {
  'use strict';


  function collectRealsMetaForRest() {
    var accounts = [];
    $('input[name="_reals_account_ids[]"]:checked').each(function () {
      accounts.push(parseInt($(this).val(), 10));
    });
    var slides = ($('#reals_slides').val() || '').split(',').map(function (x) {
      return parseInt(x, 10);
    }).filter(function (n) { return n > 0; });
    return {
      _reals_video_id: parseInt($('#reals_video_id').val(), 10) || 0,
      _reals_slides: slides,
      _reals_hashtags: $('#reals_hashtags').val() || '',
      _reals_schedule_mode: $('input[name="_reals_schedule_mode"]:checked').val() || 'immediate',
      _reals_schedule_delay: parseInt($('input[name="_reals_schedule_delay"]').val(), 10) || 30,
      _reals_schedule_exact: $('input[name="_reals_schedule_exact"]').val() || '',
      _reals_account_ids: accounts,
      _reals_li_link_in_comment: $('input[name="_reals_li_link_in_comment"]').is(':checked') ? 1 : 0,
      _reals_caption_facebook: $('#reals_cap_facebook').val() || '',
      _reals_caption_instagram: $('#reals_cap_instagram').val() || '',
      _reals_caption_tiktok: $('#reals_cap_tiktok').val() || '',
      _reals_caption_linkedin: $('#reals_cap_linkedin').val() || ''
    };
  }

  function syncRealsMetaToEditor() {
    try {
      if (!window.wp || !wp.data || !wp.data.dispatch) return;
      var edit = wp.data.dispatch('core/editor');
      if (!edit || typeof edit.editPost !== 'function') return;
      edit.editPost({ meta: collectRealsMetaForRest() });
    } catch (e) {}
  }

  function updateFormat() {
    var hasVideo = parseInt($('#reals_video_id').val(), 10) > 0;
    var slides = ($('#reals_slides').val() || '').split(',').filter(Boolean);
    var $badge = $('#reals-format-badge');
    var text, fmt;
    if (hasVideo) {
      fmt = 'video';
      text = (window.realsMeta && realsMeta.i18n.video) || 'Video';
    } else if (slides.length >= 2) {
      fmt = 'carousel';
      text = ((window.realsMeta && realsMeta.i18n.carousel) || 'Carousel') + ' (' + slides.length + ')';
    } else if (slides.length === 1) {
      fmt = 'image';
      text = (window.realsMeta && realsMeta.i18n.image) || 'Jeden obrázek';
    } else {
      fmt = 'article';
      text = (window.realsMeta && realsMeta.i18n.article) || 'Article';
    }
    $badge.attr('data-format', fmt).text(text);
    $('#reals_slide_count').text(slides.length);
  }

  function bindCaptionCounters() {
    $('.reals-caption').on('input', function () {
      var max = parseInt($(this).data('max'), 10) || 2200;
      var len = $(this).val().length;
      $(this).siblings('.reals-char-count').find('.cnt').text(len);
    });
  }

  function pickVideo() {
    var frame = wp.media({
      title: (realsMeta && realsMeta.i18n.selectVideo) || 'Select video',
      library: { type: 'video' },
      multiple: false
    });
    frame.on('select', function () {
      var att = frame.state().get('selection').first().toJSON();
      $('#reals_video_id').val(att.id);
      $('#reals_video_label').text(att.filename || att.title || ('#' + att.id));
      $('#reals_clear_video').show();
      updateFormat();
      if (window.realsPreviewRefresh) window.realsPreviewRefresh();
    });
    frame.open();
  }

  function pickSlides() {
    var frame = wp.media({
      title: (realsMeta && realsMeta.i18n.selectImages) || 'Select images',
      library: { type: 'image' },
      multiple: true
    });
    frame.on('select', function () {
      var selection = frame.state().get('selection').toJSON();
      var max = (realsMeta && realsMeta.ttMax) || 35;
      var ids = [];
      var $prev = $('#reals_slides_preview').empty();
      selection.slice(0, max).forEach(function (att) {
        ids.push(att.id);
        var thumb = (att.sizes && att.sizes.thumbnail && att.sizes.thumbnail.url)
          || (att.sizes && att.sizes.medium && att.sizes.medium.url)
          || att.url;
        var full = (att.sizes && att.sizes.medium && att.sizes.medium.url)
          || (att.sizes && att.sizes.large && att.sizes.large.url)
          || att.url;
        $prev.append($('<img>').attr({ src: thumb, 'data-id': att.id, 'data-url': full, alt: '' }));
      });
      $('#reals_slides').val(ids.join(','));
      $('#reals_clear_slides').toggle(ids.length > 0);
      updateFormat();
      if (window.realsPreviewRefresh) window.realsPreviewRefresh();
    });
    frame.open();
  }

  $(function () {
    $('#reals_pick_video').on('click', function (e) {
      e.preventDefault();
      pickVideo();
    });
    $('#reals_clear_video').on('click', function (e) {
      e.preventDefault();
      $('#reals_video_id').val('0');
      $('#reals_video_label').text('—');
      $(this).hide();
      updateFormat();
      if (window.realsPreviewRefresh) window.realsPreviewRefresh();
    });
    $('#reals_pick_slides').on('click', function (e) {
      e.preventDefault();
      pickSlides();
    });
    $('#reals_clear_slides').on('click', function (e) {
      e.preventDefault();
      $('#reals_slides').val('');
      $('#reals_slides_preview').empty();
      $(this).hide();
      updateFormat();
      if (window.realsPreviewRefresh) window.realsPreviewRefresh();
    });
    $('input[name="_reals_schedule_mode"]').on('change', function () {
      var v = $(this).val();
      $('.reals-delay-wrap').toggle(v === 'delay');
      $('.reals-exact-wrap').toggle(v === 'exact');
    });

    // Gutenberg-safe odeslání (AJAX)
    $('#reals_send_selected').on('click', function (e) {
      e.preventDefault();
      var $btn = $(this);
      var $st = $('#reals_send_status');
      if (!window.realsMeta || !realsMeta.ajaxUrl) {
        $st.text('Chybí AJAX konfigurace.').css('color', '#b32d2e');
        return;
      }
      var postId = parseInt($('#post_ID').val(), 10) || (realsMeta.postId || 0);
      if (!postId) {
        $st.text('Neznámé ID příspěvku – nejdřív uložte koncept.').css('color', '#b32d2e');
        return;
      }
      var accounts = [];
      $('input[name="_reals_account_ids[]"]:checked').each(function () {
        accounts.push($(this).val());
      });
      if (!accounts.length) {
        $st.text('Zaškrtněte alespoň jeden účet.').css('color', '#b32d2e');
        return;
      }
      var mode = $('input[name="_reals_schedule_mode"]:checked').val() || 'immediate';
      var data = {
        action: 'reals_send_selected',
        nonce: realsMeta.ajaxNonce,
        post_id: postId,
        _reals_video_id: $('#reals_video_id').val() || 0,
        _reals_slides: $('#reals_slides').val() || '',
        _reals_hashtags: $('#reals_hashtags').val() || '',
        _reals_schedule_mode: mode,
        _reals_schedule_delay: $('input[name="_reals_schedule_delay"]').val() || 30,
        _reals_schedule_exact: $('input[name="_reals_schedule_exact"]').val() || '',
        _reals_account_ids: accounts,
        _reals_li_link_in_comment: $('input[name="_reals_li_link_in_comment"]').is(':checked') ? 1 : 0,
        _reals_delete_video_after_publish: $('input[name="_reals_delete_video_after_publish"]').is(':checked') ? 1 : 0,
        _reals_caption_facebook: $('#reals_cap_facebook').val() || '',
        _reals_caption_instagram: $('#reals_cap_instagram').val() || '',
        _reals_caption_tiktok: $('#reals_cap_tiktok').val() || '',
        _reals_caption_linkedin: $('#reals_cap_linkedin').val() || ''
      };
      $btn.prop('disabled', true);
      $st.text('Odesílám…').css('color', '#2271b1');
      $.post(realsMeta.ajaxUrl, data)
        .done(function (res) {
          if (res && res.success) {
            $st.text((res.data && res.data.message) || 'OK').css('color', '#00a32a');
            setTimeout(function () { window.location.reload(); }, 900);
          } else {
            var msg = (res && res.data && res.data.message) || 'Odeslání selhalo.';
            $st.text(msg).css('color', '#b32d2e');
            $btn.prop('disabled', false);
          }
        })
        .fail(function (xhr) {
          var msg = 'Síťová chyba';
          try {
            var j = JSON.parse(xhr.responseText);
            if (j && j.data && j.data.message) msg = j.data.message;
          } catch (err) {}
          $st.text(msg).css('color', '#b32d2e');
          $btn.prop('disabled', false);
        });
    });

    bindCaptionCounters();
    updateFormat();

    // Gutenberg: před publish/save propsat meta box do REST editor store
    $(document).on('change input', '.reals-meta-box input, .reals-meta-box textarea, .reals-meta-box select', function () {
      syncRealsMetaToEditor();
    });
    syncRealsMetaToEditor();
    if (window.wp && wp.data && wp.data.subscribe) {
      var wasSaving = false;
      wp.data.subscribe(function () {
        try {
          var saving = wp.data.select('core/editor').isSavingPost();
          var autosave = wp.data.select('core/editor').isAutosavingPost();
          if (!wasSaving && saving && !autosave) {
            syncRealsMetaToEditor();
          }
          wasSaving = saving;
        } catch (e) {}
      });
    }
  });
})(jQuery);
