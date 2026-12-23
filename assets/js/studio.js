(function ($) {
  'use strict';

  if (typeof realsStudio === 'undefined') {
    return;
  }

  var state = {
    contentMode: 'video',
    previewNet: 'tiktok',
    captionTab: 'common',
    captions: { common: '', tiktok: '', instagram: '', facebook: '', linkedin: '' },
    hashtags: [],
    videoId: 0,
    videoUrl: '',
    videoName: '',
    slides: [],
    sourcePostId: 0,
    article: null,
    videoFrame: null,
    imageFrame: null
  };

  var CHAR_LIMITS = (realsStudio.limits && realsStudio.limits.chars) || {
    tiktok: 2200, instagram: 2200, facebook: null, linkedin: 3000
  };
  var HASH_LIMITS = (realsStudio.limits && realsStudio.limits.hashtags) || {
    tiktok: 100, instagram: 30, facebook: 100, linkedin: 5, warn: 10
  };

  function setStatus(msg, type) {
    var $el = $('#rs_status');
    $el.removeClass('is-ok is-err');
    if (type === 'ok') $el.addClass('is-ok');
    if (type === 'err') $el.addClass('is-err');
    $el.text(msg || '');
  }

  function normalizeTag(raw) {
    var t = String(raw || '').trim().replace(/^#+/, '').replace(/\s+/g, '');
    return t ? ('#' + t) : '';
  }

  function parseHashtagString(str) {
    var out = [], seen = {};
    String(str || '').split(/[\s,]+/).forEach(function (part) {
      var tag = normalizeTag(part);
      if (!tag) return;
      var key = tag.toLowerCase();
      if (seen[key]) return;
      seen[key] = true;
      out.push(tag);
    });
    return out;
  }

  function hashtagString() { return state.hashtags.join(' '); }

  function activeNetworks() {
    var nets = [];
    $('.rs-account-cb:checked').each(function () {
      var n = $(this).data('network');
      if (n && nets.indexOf(n) === -1) nets.push(n);
    });
    return nets;
  }

  function finalCaptionText(networkOrTab) {
    var body = '';
    if (!networkOrTab || networkOrTab === 'common') {
      body = state.captions.common || '';
    } else {
      body = state.captions[networkOrTab] || '';
      if (body === '') body = state.captions.common || '';
    }
    body = String(body).replace(/\s+$/, '');
    var tags = state.hashtags.slice();
    if (!tags.length) return body;
    var lower = body.toLowerCase();
    var extra = tags.filter(function (t) { return lower.indexOf(t.toLowerCase()) === -1; });
    if (!extra.length) return body;
    return body + (body ? '\n\n' : '') + extra.join(' ');
  }

  function charLimitFor(tab) {
    if (tab === 'common') {
      var nets = activeNetworks();
      if (!nets.length) {
        return Math.min(CHAR_LIMITS.tiktok || 2200, CHAR_LIMITS.instagram || 2200, CHAR_LIMITS.linkedin || 3000);
      }
      var min = null;
      nets.forEach(function (n) {
        var lim = CHAR_LIMITS[n];
        if (lim == null) return;
        if (min === null || lim < min) min = lim;
      });
      return min;
    }
    return CHAR_LIMITS[tab] != null ? CHAR_LIMITS[tab] : null;
  }

  function hashLimitFor(tab) {
    if (tab === 'common') {
      var nets = activeNetworks();
      if (!nets.length) return HASH_LIMITS.instagram || 30;
      var min = 999;
      nets.forEach(function (n) {
        var lim = HASH_LIMITS[n] != null ? HASH_LIMITS[n] : 100;
        if (lim < min) min = lim;
      });
      return min;
    }
    return HASH_LIMITS[tab] != null ? HASH_LIMITS[tab] : 30;
  }

  function truncateAtWord(text, max) {
    if (max == null || max <= 0 || text.length <= max) return text;
    var slice = text.slice(0, max);
    var sp = slice.lastIndexOf(' ');
    if (sp > max * 0.6) slice = slice.slice(0, sp);
    return slice.replace(/\s+$/, '') + '…';
  }

  function updateHashCount() {
    var n = state.hashtags.length;
    var limit = hashLimitFor(state.captionTab);
    var warnAt = HASH_LIMITS.warn || 10;
    $('#rs_hash_n').text(String(n));
    $('#rs_hash_limit').text(String(limit));
    var $c = $('#rs_hash_count');
    $c.removeClass('is-warn is-over');
    if (n > limit) $c.addClass('is-over');
    else if (n > warnAt) $c.addClass('is-warn');
  }

  function updateCharCount() {
    var tab = state.captionTab;
    var full = finalCaptionText(tab === 'common' ? 'common' : tab);
    var n = full.length;
    var limit = charLimitFor(tab);
    var $count = $('#rs_charcount');
    var $warn = $('#rs_char_warn');
    $('#rs_char_n').text(String(n));
    if (limit == null) {
      $('#rs_char_limit').text('∞');
      $count.removeClass('is-over is-near');
      $warn.attr('hidden', true).text('');
    } else {
      $('#rs_char_limit').text(String(limit));
      $count.toggleClass('is-over', n > limit);
      $count.toggleClass('is-near', n > limit * 0.9 && n <= limit);
      if (n > limit) {
        var netLabel = tab === 'common' ? 'vybrané sítě' : (tab.charAt(0).toUpperCase() + tab.slice(1));
        $warn.removeAttr('hidden').text('Překročen limit znaků pro ' + netLabel + ' – text bude oříznut');
      } else {
        $warn.attr('hidden', true).text('');
      }
    }
    updateHashCount();
    renderPreview();
  }

  function renderHashChips() {
    var $box = $('#rs_hash_chips').empty();
    state.hashtags.forEach(function (tag, i) {
      var $chip = $('<span class="rs-hash-chip"></span>');
      $chip.append(document.createTextNode(tag + ' '));
      $('<button type="button" class="rs-hash-x" aria-label="Odebrat">×</button>')
        .on('click', function () {
          state.hashtags.splice(i, 1);
          renderHashChips();
          updateCharCount();
        })
        .appendTo($chip);
      $box.append($chip);
    });
    updateHashCount();
  }

  function addHashtag(raw) {
    var changed = false;
    String(raw || '').split(/[,\s]+/).forEach(function (p) {
      var tag = normalizeTag(p);
      if (!tag) return;
      var key = tag.toLowerCase();
      if (state.hashtags.some(function (h) { return h.toLowerCase() === key; })) return;
      state.hashtags.push(tag);
      changed = true;
    });
    if (changed) {
      renderHashChips();
      updateCharCount();
    }
  }

  function saveCaptionFromTextarea() {
    state.captions[state.captionTab] = $('#rs_caption').val() || '';
  }

  function setCaptionTab(tab) {
    saveCaptionFromTextarea();
    state.captionTab = tab;
    $('.rs-caption-tab').removeClass('is-active');
    $('.rs-caption-tab[data-caption-tab="' + tab + '"]').addClass('is-active');
    var val = state.captions[tab] || '';
    if (tab !== 'common' && val === '') {
      $('#rs_caption').val(state.captions.common || '');
    } else {
      $('#rs_caption').val(val);
    }
    if (tab === 'tiktok' || tab === 'instagram' || tab === 'facebook' || tab === 'linkedin') {
      setPreviewNet(tab);
    }
    updateCharCount();
  }

  function setContentMode(mode) {
    state.contentMode = mode;
    $('.rs-content-tab').removeClass('is-active');
    $('.rs-content-tab[data-content-mode="' + mode + '"]').addClass('is-active');
    $('.rs-media-pane').attr('hidden', true).removeClass('is-active');
    $('.rs-media-pane[data-pane="' + mode + '"]').removeAttr('hidden').addClass('is-active');
    var needVideo = mode !== 'video';
    $('.rs-tt-video-only').prop('hidden', !needVideo);
    if (needVideo) $('.rs-account-cb[data-network="tiktok"]').prop('checked', false);
    updateCharCount();
  }

  function setPreviewNet(net) {
    state.previewNet = net;
    $('.rs-preview-tab').removeClass('is-active');
    $('.rs-preview-tab[data-preview-net="' + net + '"]').addClass('is-active');
    var vertical = net === 'tiktok' || net === 'instagram';
    $('#rs_frame_vertical').prop('hidden', !vertical).toggleClass('is-active', vertical);
    $('#rs_frame_feed').prop('hidden', vertical).toggleClass('is-active', !vertical);
    if (net === 'instagram') {
      $('.rs-side-tiktok').attr('hidden', true);
      $('.rs-side-ig').removeAttr('hidden');
      $('#rs_phone_screen').attr('data-skin', 'instagram');
    } else {
      $('.rs-side-ig').attr('hidden', true);
      $('.rs-side-tiktok').removeAttr('hidden');
      $('#rs_phone_screen').attr('data-skin', 'tiktok');
    }
    var hints = {
      tiktok: 'Živý náhled · TikTok 9:16',
      instagram: 'Živý náhled · Instagram Reels 9:16',
      facebook: 'Živý náhled · Facebook feed',
      linkedin: 'Živý náhled · LinkedIn feed'
    };
    $('#rs_preview_hint').text(hints[net] || '');
    renderPreview();
  }

  function firstAccountLabel(net) {
    var name = realsStudio.siteName || 'Reals';
    $('.rs-account-cb[data-network="' + net + '"]:checked').each(function () {
      var row = $(this).closest('.rs-toggle-row').find('.rs-toggle-label').text();
      if (row) name = row;
      return false;
    });
    if (!$('.rs-account-cb[data-network="' + net + '"]:checked').length) {
      var $any = $('.rs-account-cb[data-network="' + net + '"]').first();
      if ($any.length) name = $any.closest('.rs-toggle-row').find('.rs-toggle-label').text() || name;
    }
    return name;
  }

  function mediaReady() {
    if (state.contentMode === 'video') return state.videoId > 0 && !!state.videoUrl;
    if (state.contentMode === 'gallery') return state.slides.length > 0;
    if (state.contentMode === 'article') return state.sourcePostId > 0;
    return false;
  }

  function attachmentUrl(att) {
    if (!att) return '';
    if (att.sizes) {
      if (att.sizes.large && att.sizes.large.url) return att.sizes.large.url;
      if (att.sizes.medium_large && att.sizes.medium_large.url) return att.sizes.medium_large.url;
      if (att.sizes.full && att.sizes.full.url) return att.sizes.full.url;
      if (att.sizes.medium && att.sizes.medium.url) return att.sizes.medium.url;
    }
    return att.url || att.link || '';
  }

  function attachmentThumb(att) {
    if (!att) return '';
    if (att.sizes && att.sizes.thumbnail && att.sizes.thumbnail.url) return att.sizes.thumbnail.url;
    if (att.sizes && att.sizes.medium && att.sizes.medium.url) return att.sizes.medium.url;
    return attachmentUrl(att);
  }

  function primaryImageUrl() {
    if (state.contentMode === 'gallery' && state.slides[0]) {
      return state.slides[0].url || state.slides[0].thumb || '';
    }
    if (state.contentMode === 'article' && state.article) {
      return state.article.thumb || '';
    }
    return '';
  }

  function renderPreview() {
    var net = state.previewNet;
    var limit = CHAR_LIMITS[net];
    var full = finalCaptionText(net);
    var over = limit != null && full.length > limit;
    var shown = over ? truncateAtWord(full, limit) : full;
    var user = firstAccountLabel(net);
    var has = mediaReady();

    $('#rs_preview_user').text(user.indexOf('@') === 0 ? user : '@' + String(user).replace(/\s+/g, '').toLowerCase().slice(0, 24));
    $('#rs_feed_name').text(user);
    $('#rs_feed_avatar').text((user || 'R').charAt(0).toUpperCase());

    function applyCaption($el) {
      $el.empty();
      if (!over) { $el.text(shown || '…'); return; }
      $el.append(document.createTextNode(shown.replace(/…$/, '')));
      $el.append($('<span class="rs-caption-cut"></span>').text('… [oříznuto]'));
    }
    applyCaption($('#rs_preview_caption'));
    applyCaption($('#rs_feed_text'));

    var $screen = $('#rs_phone_screen');
    var video = document.getElementById('rs_preview_video');
    var img = document.getElementById('rs_preview_image');
    var feedVideo = document.getElementById('rs_feed_video');
    var feedImg = document.getElementById('rs_feed_image');
    var $link = $('#rs_feed_link');

    if (video) { video.pause(); video.removeAttribute('src'); video.load(); }
    if (feedVideo) {
      feedVideo.pause();
      feedVideo.removeAttribute('src');
      feedVideo.load();
      feedVideo.hidden = true;
      feedVideo.classList.remove('is-visible');
    }
    if (img) {
      img.removeAttribute('src');
      img.hidden = true;
      img.style.display = '';
    }
    if (feedImg) {
      feedImg.removeAttribute('src');
      feedImg.hidden = true;
      feedImg.classList.remove('is-visible');
    }
    $link.attr('hidden', true);
    $screen.removeClass('has-video has-image');
    $('#rs_preview_empty').hide();

    if (!has) {
      $('#rs_preview_empty').show();
      return;
    }

    if (state.contentMode === 'video' && state.videoUrl) {
      if (net === 'tiktok' || net === 'instagram') {
        if (video) {
          video.src = state.videoUrl;
          video.load();
          var p = video.play();
          if (p && p.catch) p.catch(function () {});
          $screen.addClass('has-video');
        }
      } else if (feedVideo) {
        feedVideo.hidden = false;
        feedVideo.classList.add('is-visible');
        feedVideo.src = state.videoUrl;
        feedVideo.load();
        var p2 = feedVideo.play();
        if (p2 && p2.catch) p2.catch(function () {});
      }
      return;
    }

    var imageUrl = primaryImageUrl();
    if ((state.contentMode === 'gallery' || state.contentMode === 'article') && imageUrl) {
      // Instagram + TikTok (vertikální)
      if (net === 'tiktok' || net === 'instagram') {
        if (img) {
          img.src = imageUrl;
          img.hidden = false;
          img.style.display = 'block';
          $screen.addClass('has-image');
        }
      } else {
        // Facebook + LinkedIn (feed)
        if (feedImg) {
          feedImg.src = imageUrl;
          feedImg.hidden = false;
          feedImg.classList.add('is-visible');
        }
      }
      if (state.contentMode === 'article' && state.article && (net === 'facebook' || net === 'linkedin')) {
        $link.removeAttr('hidden');
        $('#rs_feed_link_host').text(realsStudio.siteHost || '');
        $('#rs_feed_link_title').text(state.article.title || '');
        $('#rs_feed_link_img').css(
          'background-image',
          state.article.thumb ? ('url(' + state.article.thumb + ')') : 'none'
        );
      }
      return;
    }

    // Galerie bez URL (nemělo by nastat) – prázdný stav
    if (state.contentMode === 'gallery') {
      $('#rs_preview_empty').text(realsStudio.i18n.noMedia || 'Vyberte médium').show();
      return;
    }

    if (state.contentMode === 'article' && state.article) {
      if (net === 'facebook' || net === 'linkedin') {
        $link.removeAttr('hidden');
        $('#rs_feed_link_host').text(realsStudio.siteHost || '');
        $('#rs_feed_link_title').text(state.article.title || '');
        $('#rs_feed_link_img').css('background-image', 'none');
      } else {
        $screen.removeClass('has-video has-image');
        $('#rs_preview_empty').text(state.article.title || realsStudio.i18n.noMedia).show();
      }
    }
  }

  function pickVideo() {
    if (state.videoFrame) { state.videoFrame.open(); return; }
    state.videoFrame = wp.media({
      title: realsStudio.i18n.pickVideo,
      library: { type: 'video' },
      multiple: false,
      button: { text: realsStudio.i18n.pickVideo }
    });
    state.videoFrame.on('select', function () {
      var att = state.videoFrame.state().get('selection').first().toJSON();
      state.videoId = att.id || 0;
      state.videoUrl = att.url || '';
      state.videoName = att.filename || att.title || ('#' + state.videoId);
      $('#rs_video_id').val(String(state.videoId));
      $('#rs_video_name').text(state.videoName);
      $('#rs_pick_video').text(realsStudio.i18n.changeVideo);
      renderPreview();
    });
    state.videoFrame.open();
  }

  function pickImages() {
    if (state.imageFrame) { state.imageFrame.open(); return; }
    state.imageFrame = wp.media({
      title: realsStudio.i18n.pickImages,
      library: { type: 'image' },
      multiple: true,
      button: { text: realsStudio.i18n.pickImages }
    });
    state.imageFrame.on('select', function () {
      var selection = state.imageFrame.state().get('selection');
      state.slides = [];
      selection.each(function (model) {
        var att = model.toJSON();
        var url = attachmentUrl(att);
        var thumb = attachmentThumb(att) || url;
        if (!url && att.id) {
          // Fallback – někdy media JSON nemá sizes u malých souborů
          url = att.url || '';
        }
        state.slides.push({ id: att.id, url: url, thumb: thumb || url });
      });
      $('#rs_slide_ids').val(state.slides.map(function (s) { return s.id; }).join(','));
      $('#rs_slides_name').text(state.slides.length ? (state.slides.length + ' obrázků') : 'Žádné obrázky');
      $('#rs_pick_images').text(realsStudio.i18n.changeImages);
      var $box = $('#rs_thumbs').empty();
      state.slides.forEach(function (s) {
        $('<img>', { src: s.thumb || s.url, alt: '', class: 'rs-thumb' }).appendTo($box);
      });
      renderPreview();
    });
    state.imageFrame.open();
  }

  function onArticleChange() {
    var $opt = $('#rs_source_post option:selected');
    var id = parseInt($opt.val(), 10) || 0;
    state.sourcePostId = id;
    if (!id) { state.article = null; renderPreview(); return; }
    state.article = {
      title: $opt.data('title') || $opt.text(),
      excerpt: $opt.data('excerpt') || '',
      url: $opt.data('url') || '',
      thumb: $opt.data('thumb') || ''
    };
    var parts = [];
    if (state.article.title) parts.push(state.article.title);
    if (state.article.excerpt) parts.push(state.article.excerpt);
    if (state.article.url) parts.push(state.article.url);
    if (!state.captions.common) {
      state.captions.common = parts.join('\n\n');
      if (state.captionTab === 'common') $('#rs_caption').val(state.captions.common);
      updateCharCount();
    } else {
      renderPreview();
    }
  }

  function selectedAccounts() {
    var ids = [];
    $('.rs-account-cb:checked').each(function () {
      var id = parseInt($(this).val(), 10);
      if (id > 0) ids.push(id);
    });
    return ids;
  }

  function publish() {
    saveCaptionFromTextarea();
    if (!mediaReady()) { setStatus(realsStudio.i18n.needMedia, 'err'); return; }
    var accounts = selectedAccounts();
    if (!accounts.length) { setStatus(realsStudio.i18n.needAccount, 'err'); return; }
    if (state.contentMode !== 'video') {
      var onlyTt = true;
      $('.rs-account-cb:checked').each(function () {
        if ($(this).data('network') !== 'tiktok') onlyTt = false;
      });
      if (onlyTt) { setStatus(realsStudio.i18n.ttVideoOnly, 'err'); return; }
    }

    var mode = $('input[name="rs_mode"]:checked').val() || 'immediate';
    var payload = {
      action: 'reals_studio_publish',
      nonce: realsStudio.nonce,
      content_mode: state.contentMode,
      video_id: state.contentMode === 'video' ? state.videoId : 0,
      slide_ids: state.contentMode === 'gallery' ? state.slides.map(function (s) { return s.id; }) : [],
      source_post_id: state.contentMode === 'article' ? state.sourcePostId : 0,
      account_ids: accounts,
      caption: state.captions.common || '',
      caption_tiktok: state.captions.tiktok || '',
      caption_instagram: state.captions.instagram || '',
      caption_facebook: state.captions.facebook || '',
      caption_linkedin: state.captions.linkedin || '',
      hashtags: hashtagString(),
      mode: mode,
      exact_at: $('#rs_exact_at').val() || '',
      tiktok_privacy: $('#rs_tt_privacy').val() || 'SELF_ONLY',
      tiktok_disable_comment: $('#rs_tt_no_comment').is(':checked') ? 1 : 0,
      tiktok_allow_duet: $('#rs_tt_duet').is(':checked') ? 1 : 0,
      title: state.contentMode === 'video' ? (state.videoName || '') : (state.contentMode === 'article' && state.article ? state.article.title : '')
    };

    var $btn = $('#rs_publish');
    $btn.prop('disabled', true);
    setStatus(realsStudio.i18n.publishing, '');
    $.post(realsStudio.ajaxUrl, payload)
      .done(function (res) {
        if (res && res.success) {
          setStatus((res.data && res.data.message) || realsStudio.i18n.success, 'ok');
          window.setTimeout(function () { window.location.reload(); }, 1200);
        } else {
          setStatus((res && res.data && res.data.message) || realsStudio.i18n.error, 'err');
          $btn.prop('disabled', false);
        }
      })
      .fail(function (xhr) {
        var msg = realsStudio.i18n.error;
        try {
          var j = JSON.parse(xhr.responseText);
          if (j && j.data && j.data.message) msg = j.data.message;
        } catch (e) {}
        setStatus(msg, 'err');
        $btn.prop('disabled', false);
      });
  }

  function bindScheduleMode() {
    $('input[name="rs_mode"]').on('change', function () {
      $('#rs_exact_wrap').prop('hidden', $('input[name="rs_mode"]:checked').val() !== 'exact');
    }).first().trigger('change');
  }

  $(function () {
    state.hashtags = parseHashtagString((realsStudio.defaults && realsStudio.defaults.default_hashtags) || '');
    renderHashChips();

    $('.rs-content-tab').on('click', function () { setContentMode($(this).data('content-mode')); });
    $('.rs-preview-tab').on('click', function () { setPreviewNet($(this).data('preview-net')); });
    $('.rs-caption-tab').on('click', function () { setCaptionTab($(this).data('caption-tab')); });
    $('#rs_caption').on('input', function () {
      state.captions[state.captionTab] = $(this).val() || '';
      updateCharCount();
    });
    $('#rs_hash_input').on('keydown', function (e) {
      if (e.key === 'Enter' || e.key === ',') {
        e.preventDefault();
        addHashtag($(this).val());
        $(this).val('');
      }
    }).on('blur', function () {
      if ($(this).val()) { addHashtag($(this).val()); $(this).val(''); }
    });
    $('#rs_pick_video').on('click', pickVideo);
    $('#rs_pick_images').on('click', pickImages);
    $('#rs_source_post').on('change', onArticleChange);
    $('.rs-account-cb').on('change', function () {
      $(this).closest('.rs-platform').toggleClass(
        'is-selected',
        $(this).closest('.rs-platform').find('.rs-account-cb:checked').length > 0
      );
      updateCharCount();
    });
    $('#rs_publish').on('click', publish);
    bindScheduleMode();
    setContentMode('video');
    setPreviewNet('tiktok');
    setCaptionTab('common');
    updateCharCount();
  });
})(jQuery);
