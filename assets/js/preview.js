/**
 * Live Social Preview – real-time meta box preview (XSS-safe).
 */
(function ($) {
  'use strict';

  var state = {
    network: 'instagram',
    slideIndex: 0,
    debounceTimer: null,
    lastPayload: null
  };

  function escText(s) {
    var d = document.createElement('div');
    d.textContent = s == null ? '' : String(s);
    return d.textContent;
  }

  function setText(el, text) {
    if (!el) return;
    el.textContent = text == null ? '' : String(text);
  }

  function clearEl(el) {
    while (el && el.firstChild) el.removeChild(el.firstChild);
  }

  function avatarLetter(name) {
    var n = (name || 'R').trim();
    return n.charAt(0).toUpperCase() || 'R';
  }

  function highlightHashtags(text) {
    // Return document fragment with text nodes + .tag spans for #hashtags
    var frag = document.createDocumentFragment();
    var re = /#[\p{L}\p{N}_]+/gu;
    var last = 0;
    var m;
    var str = String(text || '');
    // Fallback if Unicode property escapes unsupported
    try {
      re = /#[\p{L}\p{N}_]+/gu;
    } catch (e) {
      re = /#[A-Za-z0-9_\u00C0-\u024F]+/g;
    }
    while ((m = re.exec(str)) !== null) {
      if (m.index > last) {
        frag.appendChild(document.createTextNode(str.slice(last, m.index)));
      }
      var span = document.createElement('span');
      span.className = 'tag';
      span.textContent = m[0];
      frag.appendChild(span);
      last = m.index + m[0].length;
    }
    if (last < str.length) {
      frag.appendChild(document.createTextNode(str.slice(last)));
    }
    return frag;
  }

  function truncatePreview(text, max) {
    if (!text || text.length <= max) return { text: text || '', truncated: false };
    var cut = text.slice(0, max);
    var sp = Math.max(cut.lastIndexOf(' '), cut.lastIndexOf('\n'));
    if (sp > max * 0.6) cut = cut.slice(0, sp);
    return { text: cut.trim(), truncated: true };
  }

  function siteName() {
    return (window.realsPreview && realsPreview.siteName) ? String(realsPreview.siteName) : 'Site';
  }

  function resolveAccountLabel(network) {
    var accounts = (window.realsPreview && realsPreview.accounts) ? realsPreview.accounts : {};
    var selected = [];
    $('input[name="_reals_account_ids[]"]:checked').each(function () {
      selected.push(String($(this).val()));
    });
    for (var i = 0; i < selected.length; i++) {
      var acc = accounts[selected[i]] || accounts[parseInt(selected[i], 10)];
      if (acc && String(acc.network || '').toLowerCase() === network) {
        return String(acc.name || '').trim();
      }
    }
    // Any account of this network (not necessarily checked) – only for display fallback of network
    return '';
  }

  function collectLocalImages() {
    var urls = [];
    $('#reals_slides_preview img').each(function () {
      var u = $(this).attr('data-url') || $(this).attr('src');
      if (u) urls.push(u);
    });
    return urls;
  }

  function collectFeaturedImage() {
    // Classic featured image
    var $img = $('#postimagediv img, #set-post-thumbnail img').first();
    if ($img.length && $img.attr('src')) {
      return $img.attr('src');
    }
    return '';
  }

  function gutenbergAttr(attr) {
    try {
      if (window.wp && wp.data && wp.data.select) {
        var ed = wp.data.select('core/editor');
        if (ed && typeof ed.getEditedPostAttribute === 'function') {
          var v = ed.getEditedPostAttribute(attr);
          return (typeof v === 'string') ? v : '';
        }
      }
    } catch (e) {}
    return '';
  }

  function collectTitle() {
    var t = $('#title').val();
    if (t) return String(t);
    var el = document.querySelector('.editor-post-title__input, h1.editor-post-title');
    if (el) {
      var txt = (el.value !== undefined ? el.value : el.textContent) || '';
      if (txt) return String(txt).trim();
    }
    return gutenbergAttr('title') || '';
  }

  function collectExcerptAndContent() {
    var excerpt = $('#excerpt').val() || gutenbergAttr('excerpt') || '';
    var content = '';
    if (typeof tinymce !== 'undefined' && tinymce.get('content')) {
      content = tinymce.get('content').getContent({ format: 'text' }) || '';
    } else if ($('#content').length) {
      content = $('#content').val() || '';
    } else {
      content = gutenbergAttr('content') || '';
      content = String(content).replace(/<[^>]+>/g, ' ');
    }
    content = String(content).replace(/\s+/g, ' ').trim();
    if (!excerpt && content) {
      excerpt = content.slice(0, 220);
      if (content.length > 220) excerpt += '…';
    }
    return { excerpt: String(excerpt).trim(), content: content };
  }

  function expandTemplate(template, vars) {
    var out = String(template || '{title}');
    Object.keys(vars).forEach(function (k) {
      out = out.split('{' + k + '}').join(vars[k] || '');
    });
    return out.replace(/[ \t]+\n/g, '\n').replace(/\n{3,}/g, '\n\n').trim();
  }

  function collectEditorState() {
    var title = collectTitle();
    var body = collectExcerptAndContent();
    var net = state.network;
    var captionField = ($('#reals_cap_' + net).val() || '').trim();
    var hashtags = ($('#reals_hashtags').val() || '').trim();
    var videoId = parseInt($('#reals_video_id').val(), 10) || 0;
    var slides = $('#reals_slides').val() || '';
    var localImages = collectLocalImages();
    var featured = collectFeaturedImage();
    var postId = parseInt($('#post_ID').val(), 10) || 0;

    return {
      post_id: postId,
      network: net,
      title: title,
      excerpt: body.excerpt,
      hashtags: hashtags,
      caption: captionField,
      video_id: videoId,
      slides: slides,
      account_label: resolveAccountLabel(net),
      site_name: siteName(),
      local_images: localImages,
      featured_image: featured,
      image_urls: localImages
    };
  }

  function fetchPreview(data, cb) {
    if (!window.realsPreview || !realsPreview.restUrl) {
      cb(null);
      return;
    }
    $.ajax({
      url: realsPreview.restUrl,
      method: 'POST',
      beforeSend: function (xhr) {
        xhr.setRequestHeader('X-WP-Nonce', realsPreview.nonce);
      },
      traditional: true,
      data: data,
      success: function (res) { cb(res); },
      error: function () { cb(null); }
    });
  }

  function renderFb(stage, res, local) {
    clearEl(stage);
    var card = document.createElement('div');
    card.className = 'rsp-card rsp-fb';

    var header = document.createElement('div');
    header.className = 'rsp-header';
    var av = document.createElement('div');
    av.className = 'rsp-avatar';
    setText(av, avatarLetter(local.account_label || res.site_name));
    header.appendChild(av);
    var info = document.createElement('div');
    var name = document.createElement('div');
    name.className = 'rsp-name';
    setText(name, local.account_label || res.site_name || 'Page');
    var sub = document.createElement('div');
    sub.className = 'rsp-sub';
    setText(sub, 'Právě teď · 🌍');
    info.appendChild(name);
    info.appendChild(sub);
    header.appendChild(info);
    card.appendChild(header);

    var cap = document.createElement('div');
    cap.className = 'rsp-caption';
    cap.appendChild(highlightHashtags(res.caption || ''));
    card.appendChild(cap);

    var media = res.media || {};
    if (media.type === 'video') {
      var m = document.createElement('div');
      m.className = 'rsp-media portrait';
      if (media.thumb) {
        var img = document.createElement('img');
        img.src = media.thumb;
        img.alt = '';
        m.appendChild(img);
      } else {
        var empty = document.createElement('div');
        empty.className = 'rsp-empty';
        setText(empty, '▶ Video / Reels');
        m.appendChild(empty);
      }
      card.appendChild(m);
    } else if (media.type === 'carousel' && media.images && media.images.length) {
      var grid = document.createElement('div');
      var imgs = media.images;
      grid.className = 'rsp-grid' + (imgs.length === 3 ? ' odd3' : '');
      var show = imgs.slice(0, 4);
      show.forEach(function (url, i) {
        var wrap = document.createElement('div');
        wrap.style.position = 'relative';
        var im = document.createElement('img');
        im.src = url;
        im.alt = '';
        wrap.appendChild(im);
        if (i === show.length - 1 && imgs.length > 4) {
          var more = document.createElement('div');
          more.style.cssText = 'position:absolute;inset:0;background:rgba(0,0,0,.45);color:#fff;display:flex;align-items:center;justify-content:center;font-weight:700;font-size:20px;';
          more.textContent = '+' + (imgs.length - 4);
          wrap.appendChild(more);
        }
        grid.appendChild(wrap);
      });
      card.appendChild(grid);
    } else if (media.thumb || media.type === 'article') {
      var link = document.createElement('div');
      link.className = 'rsp-link-card';
      if (media.thumb) {
        var timg = document.createElement('img');
        timg.src = media.thumb;
        timg.alt = '';
        timg.style.width = '100%';
        timg.style.maxHeight = '180px';
        timg.style.objectFit = 'cover';
        link.appendChild(timg);
      }
      var lb = document.createElement('div');
      lb.className = 'rsp-link-body';
      var lt = document.createElement('div');
      lt.style.fontWeight = '700';
      setText(lt, res.title || '');
      var lu = document.createElement('div');
      lu.style.color = '#6e7781';
      setText(lu, (res.permalink || '').replace(/^https?:\/\//, '').split('/')[0] || '');
      lb.appendChild(lt);
      lb.appendChild(lu);
      link.appendChild(lb);
      card.appendChild(link);
    }

    var actions = document.createElement('div');
    actions.className = 'rsp-actions';
    ['👍 To se mi líbí', '💬 Komentář', '↗ Sdílet'].forEach(function (t) {
      var s = document.createElement('span');
      setText(s, t);
      actions.appendChild(s);
    });
    card.appendChild(actions);
    stage.appendChild(card);
  }

  function renderIg(stage, res, local) {
    clearEl(stage);
    var card = document.createElement('div');
    card.className = 'rsp-card rsp-ig';

    var header = document.createElement('div');
    header.className = 'rsp-header';
    var av = document.createElement('div');
    av.className = 'rsp-avatar';
    setText(av, avatarLetter(local.account_label || res.site_name));
    header.appendChild(av);
    var name = document.createElement('div');
    name.className = 'rsp-name';
    setText(name, local.account_label || res.site_name || 'instagram');
    header.appendChild(name);
    card.appendChild(header);

    var media = res.media || {};
    var mwrap = document.createElement('div');
    var isVideo = media.type === 'video';
    mwrap.className = 'rsp-media ' + (isVideo ? 'portrait' : 'square');
    mwrap.style.position = 'relative';

    if (media.type === 'carousel' && media.images && media.images.length) {
      var idx = Math.max(0, Math.min(state.slideIndex, media.images.length - 1));
      state.slideIndex = idx;
      var img = document.createElement('img');
      img.src = media.images[idx];
      img.alt = '';
      mwrap.appendChild(img);
      if (media.images.length > 1) {
        var prev = document.createElement('button');
        prev.type = 'button';
        prev.className = 'rsp-nav prev';
        setText(prev, '‹');
        prev.addEventListener('click', function () {
          state.slideIndex = (state.slideIndex - 1 + media.images.length) % media.images.length;
          scheduleUpdate(0);
        });
        var next = document.createElement('button');
        next.type = 'button';
        next.className = 'rsp-nav next';
        setText(next, '›');
        next.addEventListener('click', function () {
          state.slideIndex = (state.slideIndex + 1) % media.images.length;
          scheduleUpdate(0);
        });
        mwrap.appendChild(prev);
        mwrap.appendChild(next);
      }
      card.appendChild(mwrap);
      var dots = document.createElement('div');
      dots.className = 'rsp-dots';
      media.images.forEach(function (_, i) {
        var d = document.createElement('i');
        if (i === idx) d.className = 'on';
        dots.appendChild(d);
      });
      card.appendChild(dots);
    } else if (isVideo) {
      if (media.thumb) {
        var vim = document.createElement('img');
        vim.src = media.thumb;
        vim.alt = '';
        mwrap.appendChild(vim);
      } else {
        var em = document.createElement('div');
        em.className = 'rsp-empty';
        setText(em, '▶ Reels');
        mwrap.appendChild(em);
      }
      card.appendChild(mwrap);
    } else if (media.thumb) {
      var sim = document.createElement('img');
      sim.src = media.thumb;
      sim.alt = '';
      mwrap.appendChild(sim);
      card.appendChild(mwrap);
    } else {
      var empty = document.createElement('div');
      empty.className = 'rsp-empty';
      setText(empty, 'Bez média');
      mwrap.appendChild(empty);
      card.appendChild(mwrap);
    }

    var icons = document.createElement('div');
    icons.className = 'rsp-ig-icons';
    setText(icons, '♡   💬   ✉');
    card.appendChild(icons);

    var likes = document.createElement('div');
    likes.className = 'rsp-likes';
    setText(likes, '128 To se mi líbí');
    card.appendChild(likes);

    var cap = document.createElement('div');
    cap.className = 'rsp-caption';
    var strong = document.createElement('strong');
    setText(strong, (local.account_label || res.site_name || 'user') + ' ');
    cap.appendChild(strong);
    var full = res.caption || '';
    var cut = truncatePreview(full, 125);
    cap.appendChild(highlightHashtags(cut.text));
    if (cut.truncated) {
      var more = document.createElement('span');
      more.className = 'more';
      setText(more, ' …více');
      cap.appendChild(more);
    }
    card.appendChild(cap);
    stage.appendChild(card);
  }

  function renderTt(stage, res, local) {
    clearEl(stage);
    var phone = document.createElement('div');
    phone.className = 'rsp-tt';

    var media = res.media || {};
    var m = document.createElement('div');
    m.className = 'rsp-tt-media';
    if (media.type === 'carousel' && media.images && media.images.length) {
      var idx = Math.max(0, Math.min(state.slideIndex, media.images.length - 1));
      state.slideIndex = idx;
      var img = document.createElement('img');
      img.src = media.images[idx];
      img.alt = '';
      m.appendChild(img);
    } else if (media.thumb) {
      var im = document.createElement('img');
      im.src = media.thumb;
      im.alt = '';
      m.appendChild(im);
    } else {
      var em = document.createElement('div');
      em.className = 'rsp-empty';
      setText(em, media.type === 'video' ? '▶ Video' : 'Photo Mode');
      em.style.background = 'transparent';
      em.style.position = 'absolute';
      em.style.inset = '0';
      em.style.display = 'flex';
      em.style.alignItems = 'center';
      em.style.justifyContent = 'center';
      m.appendChild(em);
    }
    phone.appendChild(m);

    var side = document.createElement('div');
    side.className = 'rsp-tt-side';
    ['👤', '♥\n12.4K', '💬\n318', '↪'].forEach(function (t) {
      var ico = document.createElement('div');
      ico.className = 'ico';
      setText(ico, t.split('\n')[0]);
      side.appendChild(ico);
      if (t.indexOf('\n') !== -1) {
        var lab = document.createElement('div');
        setText(lab, t.split('\n')[1]);
        side.appendChild(lab);
      }
    });
    phone.appendChild(side);

    var bottom = document.createElement('div');
    bottom.className = 'rsp-tt-bottom';
    var nm = document.createElement('div');
    nm.className = 'name';
    setText(nm, '@' + (local.account_label || res.site_name || 'creator').replace(/\s+/g, '').toLowerCase());
    bottom.appendChild(nm);
    var cap = document.createElement('div');
    cap.className = 'cap';
    cap.appendChild(highlightHashtags(res.caption || ''));
    bottom.appendChild(cap);
    phone.appendChild(bottom);

    stage.appendChild(phone);
  }

  function updateMetaPanel(res) {
    var $meta = $('#reals-preview-meta');
    if (!$meta.length) return;
    clearEl($meta[0]);

    var chars = document.createElement('div');
    chars.className = 'chars' + (res.caption_len > res.caption_max ? ' over' : '');
    setText(chars, 'Znaků: ' + res.caption_len + ' / ' + res.caption_max);
    $meta[0].appendChild(chars);

    var fmt = document.createElement('div');
    setText(fmt, 'Formát: ' + (res.format || '—'));
    $meta[0].appendChild(fmt);

    (res.warnings || []).forEach(function (w) {
      var d = document.createElement('div');
      d.className = 'warn';
      setText(d, w);
      $meta[0].appendChild(d);
    });
  }

  function mergeLocalMedia(res, local) {
    if (!res) res = {};
    res.site_name = res.site_name || local.site_name || siteName();
    if (!local.account_label) {
      // keep server-side suggestion only if present; display uses local.account_label || res.site_name
    }
    var media = res.media || { type: res.format || 'article' };
    var localImgs = local.local_images || [];
    if ((!media.images || !media.images.length) && localImgs.length) {
      media = { type: localImgs.length >= 2 ? 'carousel' : 'article', images: localImgs };
      if (localImgs.length === 1) {
        media = { type: 'article', thumb: localImgs[0] };
      }
    }
    if ((!media.thumb || media.thumb === '') && local.featured_image) {
      media.thumb = local.featured_image;
      if (!media.type || media.type === 'article') media.type = 'article';
    }
    // If format is carousel but images still empty and we have ids – keep type for warnings
    if ((res.format === 'carousel' || (local.slides || '').split(',').filter(Boolean).length >= 2)
        && (!media.images || !media.images.length) && localImgs.length) {
      media = { type: 'carousel', images: localImgs };
    }
    res.media = media;
    return res;
  }


  function renderLi(stage, res, local) {
    clearEl(stage);
    var card = document.createElement('div');
    card.className = 'rsp-card rsp-fb';
    var header = document.createElement('div');
    header.className = 'rsp-header';
    var av = document.createElement('div');
    av.className = 'rsp-avatar';
    setText(av, avatarLetter(local.account_label || res.site_name));
    header.appendChild(av);
    var info = document.createElement('div');
    var name = document.createElement('div');
    name.className = 'rsp-name';
    setText(name, local.account_label || res.site_name || 'LinkedIn');
    var sub = document.createElement('div');
    sub.className = 'rsp-sub';
    setText(sub, 'LinkedIn · právě teď');
    info.appendChild(name);
    info.appendChild(sub);
    header.appendChild(info);
    card.appendChild(header);
    var cap = document.createElement('div');
    cap.className = 'rsp-caption';
    cap.appendChild(highlightHashtags(res.caption || ''));
    card.appendChild(cap);
    var media = res.media || {};
    if (media.type === 'carousel' && media.images && media.images.length) {
      var grid = document.createElement('div');
      grid.className = 'rsp-grid';
      media.images.slice(0, 4).forEach(function (url) {
        var im = document.createElement('img');
        im.src = url;
        im.alt = '';
        grid.appendChild(im);
      });
      card.appendChild(grid);
    } else if (media.thumb || media.type === 'video') {
      var m = document.createElement('div');
      m.className = 'rsp-media';
      if (media.thumb) {
        var img = document.createElement('img');
        img.src = media.thumb;
        img.alt = '';
        m.appendChild(img);
      } else {
        var em = document.createElement('div');
        em.className = 'rsp-empty';
        setText(em, media.type === 'video' ? '▶ Video' : '');
        m.appendChild(em);
      }
      card.appendChild(m);
    }
    if (res.permalink) {
      var cmt = document.createElement('div');
      cmt.className = 'rsp-caption';
      cmt.style.borderTop = '1px solid #eaeef2';
      cmt.style.fontSize = '12px';
      cmt.style.color = '#57606a';
      setText(cmt, '1. komentář: ' + res.permalink);
      card.appendChild(cmt);
    }
    stage.appendChild(card);
  }

  function applyPreview(res, local) {
    if (!res) return;
    res = mergeLocalMedia(res, local);
    // Prefer checked account name over site_name
    local.account_label = local.account_label || '';
    var stage = document.getElementById('reals-preview-stage');
    if (!stage) return;
    if (state.network === 'facebook') renderFb(stage, res, local);
    else if (state.network === 'tiktok') renderTt(stage, res, local);
    else if (state.network === 'linkedin') renderLi(stage, res, local);
    else renderIg(stage, res, local);
    updateMetaPanel(res);
  }

  function scheduleUpdate(delay) {
    clearTimeout(state.debounceTimer);
    state.debounceTimer = setTimeout(runUpdate, delay == null ? 350 : delay);
  }

  function runUpdate() {
    var local = collectEditorState();
    if (!local.post_id) return;
    fetchPreview(local, function (res) {
      if (!res) {
        // Offline fallback: show local caption approximation + local gallery URLs
        var imgs = local.local_images || [];
        var fmt = local.video_id ? 'video' : (imgs.length >= 2 || (local.slides || '').split(',').filter(Boolean).length >= 2 ? 'carousel' : 'article');
        var media = { type: fmt };
        if (fmt === 'carousel' && imgs.length) media.images = imgs;
        else if (imgs.length === 1) { media.type = 'article'; media.thumb = imgs[0]; }
        else if (local.featured_image) media.thumb = local.featured_image;
        if (fmt === 'video') media.thumb = local.featured_image || (imgs[0] || '');
        res = {
          caption: (function () {
            var tpl = (window.realsPreview && realsPreview.captionTemplate) || '{title}\n\n{excerpt}\n\n{url}\n\n{hashtags}';
            var custom = (local.caption || '').trim();
            var tags = local.hashtags || ((window.realsPreview && realsPreview.defaultHashtags) || '');
            if (custom) return custom;
            return expandTemplate(tpl, { title: local.title || '', excerpt: local.excerpt || '', url: '', hashtags: tags });
          })(),
          caption_len: 0,
          caption_max: (window.realsMeta && realsMeta.igChars) || 2200,
          format: fmt,
          media: media,
          site_name: local.site_name || ((window.realsPreview && realsPreview.siteName) || 'Site'),
          permalink: '',
          warnings: []
        };
      }
      applyPreview(res, local);
    });
  }

  function bind() {
    $(document).on('input change', '#title, #excerpt, #content, #reals_hashtags, #reals_cap_facebook, #reals_cap_instagram, #reals_cap_tiktok, #reals_cap_linkedin, #reals_video_id, #reals_slides, input[name="_reals_account_ids[]"], .editor-post-title__input', function () {
      scheduleUpdate(350);
    });
    // TinyMCE
    if (typeof tinymce !== 'undefined') {
      $(document).on('tinymce-editor-init', function (e, ed) {
        if (ed.id === 'content') {
          ed.on('keyup change SetContent', function () { scheduleUpdate(400); });
        }
      });
    }
    $('.reals-preview-tabs button').on('click', function () {
      $('.reals-preview-tabs button').removeClass('is-active');
      $(this).addClass('is-active');
      state.network = $(this).data('network');
      state.slideIndex = 0;
      scheduleUpdate(0);
    });
    // After media picker updates hidden fields
    $(document).on('reals:media-changed', function () { scheduleUpdate(100); });
  }

  $(function () {
    if (!$('#reals-preview-wrap').length) return;
    bind();
    scheduleUpdate(100);
  });

  // Hook from meta-box.js after media change
  window.realsPreviewRefresh = function () { scheduleUpdate(50); };
})(jQuery);
