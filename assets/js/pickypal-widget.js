/**
 * PickyPal Chatbot Widget for WooCommerce
 * Vanilla JS, no external dependencies.
 * Version: 1.1.12
 *
 * @package Pickypal_Connector
 * @license GPL-2.0-or-later
 * @link    https://www.gnu.org/licenses/gpl-2.0.html
 */

(function () {
  "use strict";

  window.PickyPal = window.PickyPal || {};

  /** Logging helpers: only output when config.debug is true (opt-in per Best Practice 20). */
  function ppLog() {
    if (
      window.PickyPal &&
      window.PickyPal.config &&
      window.PickyPal.config.debug
    ) {
      console.log.apply(console, arguments);
    }
  }
  function ppWarn() {
    if (
      window.PickyPal &&
      window.PickyPal.config &&
      window.PickyPal.config.debug
    ) {
      console.warn.apply(console, arguments);
    }
  }
  function ppError() {
    if (
      window.PickyPal &&
      window.PickyPal.config &&
      window.PickyPal.config.debug
    ) {
      console.error.apply(console, arguments);
    }
  }

  ppLog("PickyPal widget script loaded!");

  const CHAT_HISTORY_KEY = "chatHistory";
  const CHAT_LOG_ID_KEY = "chatLogId";
  const CHAT_TIMESTAMP_KEY = "chatTimestamp";
  const CHAT_EXPIRY_HOURS = 1;

  // Domain-scoped persistence keys (prevents cross-store collisions)
  function ppDomainKey(domain) {
    return String(domain || "")
      .toLowerCase()
      .replace(/^https?:\/\//i, "")
      .replace(/^www\./, "")
      .trim();
  }

  function ppStorageKeys(domain) {
    var d = ppDomainKey(domain);
    return {
      history: "pickypal:chatHistory:" + d,
      logId: "pickypal:chatLogId:" + d,
      ts: "pickypal:chatTimestamp:" + d,
      cartToken: "pickypal:cartToken:" + d,
      theme: "pickypal:chatTheme:" + d,
    };
  }

  /**
   * Load persisted theme from localStorage (survives reload).
   * @param {string} domain - Shop domain
   * @returns {object|null} Theme object or null
   */
  function ppLoadTheme(domain) {
    try {
      var k = ppStorageKeys(domain);
      var raw = localStorage.getItem(k.theme);
      if (!raw) return null;
      var parsed = JSON.parse(raw);
      return parsed && typeof parsed === "object" ? parsed : null;
    } catch (e) {
      return null;
    }
  }

  /**
   * Persist theme to localStorage so it survives reload.
   * @param {string} domain - Shop domain
   * @param {object} theme - Full theme object (primaryColor, secondaryColor, etc.)
   */
  function ppSaveTheme(domain, theme) {
    if (!theme || typeof theme !== "object") return;
    try {
      var k = ppStorageKeys(domain);
      localStorage.setItem(k.theme, JSON.stringify(theme));
    } catch (e) {
      // ignore
    }
  }

  /**
   * Domain for cart API (used for Cart-Token localStorage key).
   * @returns {string}
   */
  function ppGetCartDomain() {
    var config =
      typeof window !== "undefined" &&
      window.PickyPal &&
      window.PickyPal.config &&
      window.PickyPal.config.shopDomain;
    if (config && String(config).trim()) return String(config).trim();
    if (
      typeof window !== "undefined" &&
      window.location &&
      window.location.hostname
    )
      return window.location.hostname || "";
    return "";
  }

  function ppGetCartTokenFromStorage() {
    try {
      var k = ppStorageKeys(ppGetCartDomain());
      return localStorage.getItem(k.cartToken);
    } catch (e) {
      return null;
    }
  }

  function ppSetCartTokenInStorage(token) {
    if (!token || typeof token !== "string") return;
    try {
      var k = ppStorageKeys(ppGetCartDomain());
      localStorage.setItem(k.cartToken, token);
    } catch (e) {
      // ignore
    }
  }

  function ppIsChatExpired(tsMs) {
    if (!tsMs) return true;
    var hoursDiff = (Date.now() - tsMs) / (1000 * 60 * 60);
    return hoursDiff >= CHAT_EXPIRY_HOURS;
  }

  function ppClearChat(domain) {
    try {
      var k = ppStorageKeys(domain);
      localStorage.removeItem(k.history);
      localStorage.removeItem(k.logId);
      localStorage.removeItem(k.ts);
      localStorage.removeItem(k.theme);
    } catch (e) {
      // ignore
    }
  }

  function ppLoadChat(domain) {
    try {
      var k = ppStorageKeys(domain);
      var ts = parseInt(localStorage.getItem(k.ts) || "", 10);
      if (!ts || ppIsChatExpired(ts)) {
        ppClearChat(domain);
        return null;
      }
      var raw = localStorage.getItem(k.history);
      if (!raw) return null;
      var parsed = JSON.parse(raw);
      if (!Array.isArray(parsed)) return null;
      var chatLogId = localStorage.getItem(k.logId) || null;
      return { messages: parsed, chatLogId: chatLogId };
    } catch (e) {
      return null;
    }
  }

  function ppSaveChat(domain, state) {
    try {
      var k = ppStorageKeys(domain);
      var msgs = Array.isArray(state && state.messages) ? state.messages : [];
      localStorage.setItem(k.history, JSON.stringify(msgs));
      localStorage.setItem(k.ts, String(Date.now()));
      if (state && state.chatLogId)
        localStorage.setItem(k.logId, String(state.chatLogId));
    } catch (e) {
      // storage may be blocked/full; fail silently
    }
  }

  function ppNormalizeBotDataToMessage(data) {
    var res =
      data && data.response && typeof data.response === "object"
        ? data.response
        : {};
    var content =
      res.content != null
        ? res.content
        : data && (data.response || data.message) != null
          ? data.response || data.message
          : "";
    var text =
      typeof content === "string"
        ? content
        : (content && content.content) || String(content || "");
    var recommendations = Array.isArray(res.recommendations)
      ? res.recommendations
      : Array.isArray(res.products)
        ? res.products
        : [];
    var mcqOptions = Array.isArray(res.mcq_options) ? res.mcq_options : [];
    return {
      id: "m_" + Date.now() + "_" + Math.random().toString(36).slice(2, 8),
      type: "bot",
      text: text,
      timestamp: Date.now(),
      products: recommendations,
      mcqOptions: mcqOptions,
    };
  }

  // Default theme (matches Chatbot ThemeContext – Lodaites-style)
  var DEFAULT_THEME = {
    gradientColor: { start: "#f4a046", end: "#d27006" },
    primaryColor: "#d27006",
    secondaryColor: "#d27006",
    backgroundColor: "#FAECDC",
    pillBackground: "#FAECDC",
  };

  // Default welcome suggestions (from ChatWelcome.jsx)
  var DEFAULT_SUGGESTIONS = [
    { text: "What can I use for joint pain and stiffness?", emoji: "🦵" },
    { text: "How to improve my sleep quality naturally?", emoji: "😴" },
    { text: "What helps with stress and anxiety?", emoji: "😰" },
    { text: "How to boost my energy levels without caffeine?", emoji: "⚡" },
    { text: "What can I use for dull and aging skin?", emoji: "💆‍♀️" },
  ];

  var WELCOME_TITLE = "How can we help you today?";
  var SUGGESTIONS_TITLE = "Suggestions";
  var LOADER_TEXT = "Picking your products...";
  var TOGGLE_LABEL = "Guide me";
  var POWERED_BY = "Powered by";
  var PLACEHOLDER = "Ask me anything";

  /**
   * Get localized string from config.i18n (from PHP wp_localize_script). Falls back to default (English).
   * @param {string} key - i18n key (e.g. 'welcomeTitle', 'addToCart')
   * @param {string} fallback - Default English string
   * @returns {string}
   */
  function getI18n(key, fallback) {
    var i18n =
      window.PickyPal && window.PickyPal.config && window.PickyPal.config.i18n;
    if (i18n && typeof i18n[key] === "string" && i18n[key].trim().length > 0)
      return i18n[key].trim();
    return fallback != null ? String(fallback) : "";
  }

  /**
   * Resolve logo URL from API response (handles logo, Logo, logoUrl, translation.logo, branding.logo, or { url }).
   * @param {object} data - API response object
   * @returns {string|undefined} Logo URL or undefined
   */
  function getLogoUrlFromData(data) {
    if (!data || typeof data !== "object") return undefined;
    var normalized = normalizeApiConfig(data) || data;
    var translation = normalized.translation || {};
    var branding = normalized.branding || {};
    var raw =
      normalized.logo ||
      normalized.Logo ||
      normalized.logoUrl ||
      normalized.logo_url ||
      translation.logo ||
      translation.Logo ||
      translation.logoUrl ||
      branding.logo ||
      branding.Logo ||
      branding.logoUrl;
    if (typeof raw === "string" && raw.trim()) return raw.trim();
    if (raw && typeof raw === "object" && typeof raw.url === "string")
      return raw.url.trim();
    return undefined;
  }

  /**
   * Bundled PickyPal logo — used only when API does not provide a logo or it fails to load.
   */
  function getFallbackLogoUrl(config) {
    return getAssetUrl(config || (window.PickyPal && window.PickyPal.config), "PickyPal_Logo.png");
  }

  /**
   * Prefer chatbot-config logo, then initialize logo.
   * @returns {string|undefined}
   */
  function resolveApiLogoUrl() {
    return (
      getLogoUrlFromData(window.PickyPal && window.PickyPal.chatbotConfig) ||
      getLogoUrlFromData(window.PickyPal && window.PickyPal.initializeData)
    );
  }

  /**
   * Apply welcome-screen logo: API URL first, bundled asset only as fallback.
   * @param {HTMLImageElement} logoImg
   * @param {object} [config]
   * @param {{allowFallback?:boolean}} [options]
   */
  function setWelcomeLogoImage(logoImg, config, options) {
    if (!logoImg) return;
    options = options || {};
    var cfg = config || (window.PickyPal && window.PickyPal.config) || {};
    var fallback = getFallbackLogoUrl(cfg);
    var apiLogo = resolveApiLogoUrl();
    var allowFallback = options.allowFallback !== false;

    logoImg.onerror = function () {
      logoImg.onerror = null;
      if (fallback) logoImg.src = fallback;
    };

    if (apiLogo) {
      var safeApiLogo = sanitizeUrl(apiLogo);
      if (safeApiLogo && safeApiLogo !== "#") {
        logoImg.src = safeApiLogo;
        return;
      }
    }

    if (allowFallback && fallback) {
      logoImg.src = fallback;
    } else {
      logoImg.removeAttribute("src");
    }
  }

  /**
   * Merge API response (primaryColor, secondaryColor, backgroundColor, pillBackground, gradientColor) into theme.
   * @param {object} apiData - Response from chatbot-config or initialize API
   * @returns {object} Theme object for the widget
   */
  function mergeThemeFromApi(apiData) {
    var branding = (apiData && apiData.branding) || {};
    var primary =
      (branding && branding.primaryColor) ||
      (apiData && apiData.primaryColor) ||
      DEFAULT_THEME.primaryColor;
    var secondary =
      (branding && branding.secondaryColor) ||
      (apiData && apiData.secondaryColor) ||
      DEFAULT_THEME.secondaryColor;
    var background =
      (branding && branding.backgroundColor) ||
      (apiData && apiData.backgroundColor) ||
      DEFAULT_THEME.backgroundColor;
    var pillBg =
      (branding && branding.pillBackground) ||
      (apiData && apiData.pillBackground) ||
      DEFAULT_THEME.pillBackground;

    // Prefer explicit gradientColor from API/branding; if missing, derive it from
    // the resolved primary color so the container background matches the theme.
    var apiGradient =
      (branding && branding.gradientColor) ||
      (apiData && apiData.gradientColor) ||
      null;
    if (!apiGradient && primary) {
      apiGradient = {
        start: primary,
        end: primary,
      };
    }
    var t = {
      gradientColor: Object.assign(
        {},
        DEFAULT_THEME.gradientColor,
        apiGradient,
      ),
      primaryColor: primary,
      secondaryColor: secondary,
      backgroundColor: background,
      pillBackground: pillBg,
    };
    // Persist any extra theme props (buttonColor, textColor, etc.) from API
    var buttonColor =
      branding && branding.buttonColor != null
        ? branding.buttonColor
        : apiData && apiData.buttonColor;
    if (buttonColor != null) t.buttonColor = buttonColor;
    var textColor =
      branding && branding.textColor != null
        ? branding.textColor
        : apiData && apiData.textColor;
    if (textColor != null) t.textColor = textColor;
    return t;
  }

  /**
   * Apply theme to the widget DOM (panel gradient, inner bg, suggestion pills, user bubbles, MCQ, inputs).
   * Call after theme is updated (e.g. when initialize API returns).
   */
  function applyThemeToDom() {
    var theme = window.PickyPal.theme || DEFAULT_THEME;
    var outer = document.getElementById("pickypal-chat-window");
    if (!outer) return;
    var dir   = sanitizeCssDirection((theme.gradientColor && theme.gradientColor.direction), "90deg");
    var start = sanitizeCssColor((theme.gradientColor && theme.gradientColor.start), "#f4a046");
    var end   = sanitizeCssColor((theme.gradientColor && theme.gradientColor.end), "#d27006");
    outer.style.background =
      "linear-gradient(" + dir + "," + start + " 0%," + end + " 100%)";
    outer.style.setProperty("--pp-primary", sanitizeCssColor(theme.primaryColor, "#f4a046"));
    outer.style.setProperty("--pp-pill-bg", sanitizeCssColor(theme.pillBackground, "#f4a046"));
    outer.style.setProperty(
      "--pp-scrollbar-thumb",
      sanitizeCssColor(theme.pillBackground || theme.backgroundColor, "#8070d4"),
    );
    outer.style.setProperty(
      "--pp-secondary",
      sanitizeCssColor(theme.secondaryColor, "#1a1a1a"),
    );
    var rotatingWrap = document.querySelector(".pp-rotatingWrap");
    if (rotatingWrap)
      rotatingWrap.style.border = "2px solid " + sanitizeCssColor(theme.primaryColor, "#f4a046");
    outer
      .querySelectorAll(".pp-suggestionBtn, .pp-suggestionChip")
      .forEach(function (btn) {
        btn.style.background = "#fff";
        btn.style.color = "#505050";
        btn.style.border = "1.5px solid " + sanitizeCssColor(theme.pillBackground, "#f4a046");
      });
    outer.querySelectorAll(".pp-userBubble").forEach(function (bubble) {
      bubble.style.backgroundColor = sanitizeCssColor(theme.pillBackground, "#f4a046");
    });
    outer.querySelectorAll(".pp-mcqOptionBtn").forEach(function (btn) {
      if (btn.disabled) return;
      var safeColor = sanitizeCssColor(theme.primaryColor, "#f4a046");
      btn.style.border = "1.5px solid " + safeColor;
      btn.style.color = safeColor;
      btn.style.background = "#fff";
      btn.style.borderColor = safeColor;
    });
    outer.querySelectorAll(".pp-inputContainer").forEach(function (el) {
      el.style.borderColor = sanitizeCssColor(theme.primaryColor, "#f4a046");
    });
    var safePrimary = sanitizeCssColor(theme.primaryColor, "#f4a046");
    outer.querySelectorAll(".pp-sendBtn").forEach(function (el) {
      el.style.color = safePrimary;
    });
    outer.querySelectorAll(".pp-closeBtn").forEach(function (el) {
      el.style.color = safePrimary;
    });
    var suggTitles = outer.querySelectorAll(".pp-suggestionsTitle");
    for (var i = 0; i < suggTitles.length; i++)
      suggTitles[i].style.color = safePrimary;
  }

  /**
   * Unwrap nested API payloads ({ data: { ... } }) when present.
   * @param {object} data
   * @returns {object|null}
   */
  function normalizeApiConfig(data) {
    if (!data || typeof data !== "object") return null;
    if (
      data.data &&
      typeof data.data === "object" &&
      !Array.isArray(data.data)
    ) {
      return data.data;
    }
    return data;
  }

  /**
   * @param {object|string} s - Suggestion item from API
   * @returns {string}
   */
  function formatSuggestionLabel(s) {
    if (typeof s === "string") return s.trim();
    var text = s && s.text != null ? String(s.text).trim() : "";
    var emoji = s && s.emoji != null ? String(s.emoji).trim() : "";
    if (text && emoji) return text + " " + emoji;
    return text || emoji || "";
  }

  /**
   * Resolve welcome suggestions from chatbot-config API data.
   * @param {object} apiConfig
   * @returns {Array}
   */
  function resolveWelcomeSuggestions(apiConfig) {
    if (!apiConfig || typeof apiConfig !== "object") return DEFAULT_SUGGESTIONS;
    var translation = apiConfig.translation || {};
    if (
      Array.isArray(translation.suggestions) &&
      translation.suggestions.length
    )
      return translation.suggestions;
    if (Array.isArray(apiConfig.suggestions) && apiConfig.suggestions.length)
      return apiConfig.suggestions;
    return DEFAULT_SUGGESTIONS;
  }

  /**
   * Resolve welcome copy; API translation wins over plugin i18n defaults.
   * @param {object} apiConfig
   * @returns {object}
   */
  function resolveWelcomeStrings(apiConfig) {
    var translation = (apiConfig && apiConfig.translation) || {};
    return {
      welcomeTitle:
        translation.welcomeHeader ||
        (apiConfig && apiConfig.welcomeHeader) ||
        getI18n("welcomeTitle", WELCOME_TITLE),
      suggestionsTitle:
        translation.suggestionsTitle ||
        (apiConfig && apiConfig.suggestionsTitle) ||
        getI18n("suggestionsTitle", SUGGESTIONS_TITLE),
      placeholder:
        translation.inputPlaceholder ||
        (apiConfig && apiConfig.inputPlaceholder) ||
        getI18n("placeholder", PLACEHOLDER),
      poweredBy:
        translation.poweredBy ||
        (apiConfig && apiConfig.poweredBy) ||
        getI18n("poweredBy", POWERED_BY),
      suggestions: resolveWelcomeSuggestions(apiConfig),
    };
  }

  /**
   * Populate welcome suggestion buttons in the DOM.
   * @param {HTMLElement} listEl
   * @param {Array} suggestionsList
   * @param {object} [theme]
   */
  function populateWelcomeSuggestionsList(listEl, suggestionsList, theme) {
    if (!listEl) return;
    var th = theme || window.PickyPal.theme || DEFAULT_THEME;
    listEl.innerHTML = "";
    if (!Array.isArray(suggestionsList)) return;
    suggestionsList.forEach(function (s) {
      var label = formatSuggestionLabel(s);
      if (!label) return;
      var btn = document.createElement("button");
      btn.type = "button";
      btn.className = "pp-suggestionBtn";
      btn.setAttribute("data-text", label);
      btn.textContent = label;
      btn.style.background = "#fff";
      btn.style.color = th.secondaryColor || "#505050";
      btn.style.border = "1.5px solid " + th.pillBackground;
      listEl.appendChild(btn);
    });
  }

  /**
   * Apply chatbot-config API data to the welcome screen (titles, suggestions, placeholder).
   * @param {object} apiData
   */
  function applyWelcomeConfig(apiData) {
    var apiConfig = normalizeApiConfig(apiData);
    if (!apiConfig) return;
    var outer = document.getElementById("pickypal-chat-window");
    if (!outer) return;
    var welcomeWrap = outer.querySelector(".pp-welcomeWrap");
    if (!welcomeWrap) return;

    var copy = resolveWelcomeStrings(apiConfig);
    var theme = window.PickyPal.theme || mergeThemeFromApi(apiConfig);

    var titleEl = welcomeWrap.querySelector(".pp-welcomeTitle");
    if (titleEl) titleEl.textContent = copy.welcomeTitle;

    var suggTitle = welcomeWrap.querySelector(".pp-suggestionsTitle");
    if (suggTitle) {
      suggTitle.textContent = copy.suggestionsTitle;
      suggTitle.style.color = theme.primaryColor;
    }

    populateWelcomeSuggestionsList(
      welcomeWrap.querySelector(".pp-suggestionsList"),
      copy.suggestions,
      theme,
    );

    var welcomeInput = welcomeWrap.querySelector(".pp-textarea");
    if (welcomeInput && copy.placeholder) {
      welcomeInput.placeholder = copy.placeholder;
    }

    var poweredByText = welcomeWrap.querySelector(".pp-poweredByText");
    if (poweredByText && copy.poweredBy) {
      poweredByText.textContent = copy.poweredBy;
    }

    var logoImg = welcomeWrap.querySelector(".pp-logoImg");
    setWelcomeLogoImage(logoImg, window.PickyPal && window.PickyPal.config, {
      allowFallback: true,
    });

    applyThemeToDom();
    ppLog(
      "PickyPal: welcome config applied",
      copy.suggestions.length,
      "suggestions",
    );
  }

  /**
   * Fetches chatbot config from the API. URL comes from config.apiUrl (set by plugin).
   * @param {string} [domain] - Optional domain query param; falls back to config.shopDomain or hostname
   * @returns {Promise<object|null>} Resolved with parsed JSON or null on error
   */
  async function fetchChatbotConfig(domain) {
    var config = window.PickyPal && window.PickyPal.config;
    if (!config || (!config.apiUrl && !config.proxyBaseUrl)) {
      ppWarn("PickyPal: fetchChatbotConfig skipped (missing config.apiUrl)");
      return Promise.resolve(null);
    }
    var domainParam =
      domain ||
      (config.shopDomain && String(config.shopDomain).trim()) ||
      (typeof window !== "undefined" &&
      window.location &&
      window.location.hostname
        ? window.location.hostname
        : "");
    var qs = "?domain=" + encodeURIComponent(domainParam);
    var url = "";
    var headers = { Accept: "application/json" };
    if (config.proxyBaseUrl && String(config.proxyBaseUrl).trim()) {
      url = String(config.proxyBaseUrl).replace(/\/$/, "") + "/config" + qs;
      headers["X-WP-Nonce"] = config.nonce || "";
      headers["X-Shop-Domain"] = domainParam || config.shopDomain || "";
    } else {
      var base =
        typeof config.apiUrl === "string" && config.apiUrl.trim()
          ? config.apiUrl.replace(/\/$/, "")
          : "";
      if (!base) return Promise.resolve(null);
      url = base + "/woocommerce/chatbot-config" + qs;
      headers["X-Api-Key"] = config.apiKey || "";
      headers["X-Shop-Domain"] = domainParam || config.shopDomain || "";
    }
    return fetch(url, { method: "GET", headers: headers })
      .then(async function (res) {
        return res.json().then(function (data) {
          ppLog("Chatbot config response:", data);
          return data;
        });
      })
      .catch(function (err) {
        ppError("Chatbot config fetch error:", err);
        return null;
      });
  }

  /**
   * Build URL and headers for the initialize API (GET).
   */
  function buildInitializeRequest(config, sessionId) {
    var baseUrl = "";
    var headers = {};
    if (config.proxyBaseUrl && String(config.proxyBaseUrl).trim()) {
      baseUrl = String(config.proxyBaseUrl).replace(/\/$/, "") + "/initialize";
      headers["X-WP-Nonce"] = config.nonce || "";
      headers["X-Shop-Domain"] = config.shopDomain || "";
    } else {
      baseUrl = config.apiUrl.replace(/\/$/, "") + "/woocommerce/initialize";
      headers["X-Api-Key"] = config.apiKey || "";
      headers["X-Shop-Domain"] = config.shopDomain || "";
    }
    var params = new URLSearchParams({
      domain: config.shopDomain,
      platform: "woocommerce",
      sessionId: sessionId,
    });
    var url = baseUrl + "?" + params.toString();
    return { url: url, headers: headers };
  }

  /**
   * Fetches initialize API (GET /initialize), console logs the full response.
   * Called on page load from init. Uses window.PickyPal.config (apiUrl, shopDomain, nonce).
   * @param {object} config - Must have apiUrl, shopDomain; nonce required for WP REST proxy
   * @returns {Promise<object|null>} Resolved with parsed JSON or null on error
   */
  async function fetchInitialize(config) {
    if (
      !config ||
      !config.shopDomain ||
      (!config.apiUrl && !config.proxyBaseUrl)
    ) {
      ppWarn(
        "PickyPal: fetchInitialize skipped (missing config.shopDomain or config.apiUrl)",
      );
      return Promise.resolve(null);
    }
    var sessionId =
      window.PickyPal._sessionId ||
      (window.PickyPal._sessionId =
        "session_" +
        Date.now() +
        "_" +
        Math.random().toString(36).slice(2, 11));
    var initRequest = buildInitializeRequest(config, sessionId);
    return fetch(initRequest.url, {
      method: "GET",
      headers: initRequest.headers,
    })
      .then(function (r) {
        return r.json();
      })
      .then(function (data) {
        ppLog("Initialize API response:", data);
        if (data) {
          window.PickyPal.initializeData = data;
          window.PickyPal.theme = mergeThemeFromApi(data);
          applyThemeToDom();
          var domain =
            (window.PickyPal.config && window.PickyPal.config.shopDomain) || "";
          if (domain) ppSaveTheme(domain, window.PickyPal.theme);
          if (data.chatLogId) {
            window.PickyPal.chatLogId = data.chatLogId;
            if (domain)
              ppSaveChat(domain, { messages: [], chatLogId: data.chatLogId });
          }
          setWelcomeLogoImage(
            document.querySelector(".pp-welcomeWrap .pp-logoImg"),
            window.PickyPal && window.PickyPal.config,
            { allowFallback: true },
          );
        }
        return data;
      })
      .catch(function (err) {
        ppError("Initialize API fetch error:", err);
        return null;
      });
  }

  /**
   * Get bundled plugin asset URL (config.assetsBaseUrl + filename).
   * Images are shipped in assets/images/ and must not rely on external CDNs.
   */
  function getAssetUrl(config, path) {
    var base =
      config && config.assetsBaseUrl
        ? config.assetsBaseUrl.replace(/\/$/, "")
        : "";
    if (!base) return "";
    return base + "/" + String(path || "").replace(/^\//, "");
  }

  /**
   * Inject Chatbot-matching CSS (scoped with .pp- prefix)
   */
  /**
   * POST to track-chatbot-interaction API (e.g. when user clicks chatbot toggle).
   * @param {object} opts - { eventType } (sessionId, domain, chatLogId are derived from widget state)
   */
  function trackChatbotInteraction(opts) {
    var eventType = (opts && opts.eventType) || "chatbot_clicked";
    var sessionId = getSessionId();
    var domain =
      (window.PickyPal &&
        window.PickyPal.config &&
        window.PickyPal.config.shopDomain) ||
      (typeof window !== "undefined" &&
      window.location &&
      window.location.hostname
        ? window.location.hostname
        : "");
    var chatLogId = (window.PickyPal && window.PickyPal.chatLogId) || "";
    var body = {
      sessionId: sessionId,
      domain: domain,
      chatLogId: chatLogId,
      eventType: eventType,
    };
    var config = window.PickyPal && window.PickyPal.config;
    var trackUrl = "";
    if (config && config.proxyBaseUrl && String(config.proxyBaseUrl).trim()) {
      trackUrl =
        String(config.proxyBaseUrl).replace(/\/$/, "") +
        "/track-chatbot-interaction";
    } else {
      trackUrl =
        config &&
        config.apiUrl &&
        typeof config.apiUrl === "string" &&
        config.apiUrl.trim()
          ? config.apiUrl.replace(/\/$/, "") +
            "/woocommerce/track-chatbot-interaction"
          : "";
    }
    if (!trackUrl) return;
    var trackHeaders = { "Content-Type": "application/json" };
    if (config && config.proxyBaseUrl) {
      trackHeaders["X-WP-Nonce"] = config.nonce || "";
      trackHeaders["X-Shop-Domain"] = domain || config.shopDomain || "";
    } else if (config) {
      trackHeaders["X-Api-Key"] = config.apiKey || "";
      trackHeaders["X-Shop-Domain"] = domain || config.shopDomain || "";
    }
    fetch(trackUrl, {
      method: "POST",
      headers: trackHeaders,
      body: JSON.stringify(body),
    }).catch(function (err) {
      ppWarn("PickyPal: track-chatbot-interaction failed", err);
    });
  }

  /**
   * POST to woocommerce/track-click when user clicks a recommended product.
   * @param {string} productId - Product ID (from rec.productId or rec.id)
   */
  function trackProductClick(productId) {
    var chatLogId = (window.PickyPal && window.PickyPal.chatLogId) || null;
    if (!chatLogId || !productId) return;
    var config = window.PickyPal && window.PickyPal.config;
    var url = "";
    if (config && config.proxyBaseUrl && String(config.proxyBaseUrl).trim()) {
      url = String(config.proxyBaseUrl).replace(/\/$/, "") + "/track-click";
    } else {
      var base =
        config &&
        config.apiUrl &&
        typeof config.apiUrl === "string" &&
        config.apiUrl.trim()
          ? config.apiUrl.replace(/\/$/, "")
          : "";
      if (!base) return;
      url = base + "/woocommerce/track-click";
    }
    var headers = { "Content-Type": "application/json" };
    if (config && config.proxyBaseUrl) {
      headers["X-WP-Nonce"] = config.nonce || "";
      headers["X-Shop-Domain"] =
        (config.shopDomain && String(config.shopDomain)) || "";
    } else if (config) {
      headers["X-Api-Key"] = config.apiKey || "";
      headers["X-Shop-Domain"] =
        (config.shopDomain && String(config.shopDomain)) || "";
    }
    fetch(url, {
      method: "POST",
      headers: headers,
      body: JSON.stringify({ chatLogId: chatLogId, productId: productId }),
    }).catch(function (err) {
      ppWarn("PickyPal: track-click failed", err);
    });
  }

  /** WooCommerce Store API cart base (relative URL for same-origin / iframe). */
  var PP_CART_API_BASE = "/wp-json/wc/store/v1";

  /**
   * Update global cart state on window.PickyPal from a cart response.
   * @param {object|null} cart
   */
  function ppUpdateCartState(cart) {
    if (typeof window === "undefined") return;
    window.PickyPal = window.PickyPal || {};
    window.PickyPal.cart = cart || null;
    window.PickyPal.cartCount = ppGetCartCount(cart || {});
  }

  /**
   * Get current cart. Uses credentials: 'include' for session.
   * Sends Cart-Token from localStorage when available; stores Cart-Token and Nonce from response.
   * @returns {Promise<object|null>} Cart data or null on error
   */
  function ppGetCart() {
    var headers = { Accept: "application/json" };
    var storedCartToken = ppGetCartTokenFromStorage();
    if (storedCartToken) headers["Cart-Token"] = storedCartToken;
    return fetch(PP_CART_API_BASE + "/cart", {
      method: "GET",
      headers: headers,
      credentials: "include",
    })
      .then(function (r) {
        var cartToken = r.headers.get("Cart-Token");
        if (cartToken) ppSetCartTokenInStorage(cartToken);
        var nonce =
          r.headers.get("Nonce") || r.headers.get("X-WC-Store-API-Nonce");
        if (nonce && typeof window !== "undefined" && window.PickyPal) {
          window.PickyPal._storeApiNonce = nonce;
        }
        return r.ok ? r.json() : null;
      })
      .then(function (cart) {
        ppUpdateCartState(cart);
        return cart;
      })
      .catch(function (err) {
        ppWarn("PickyPal: get cart failed", err);
        return null;
      });
  }

  /**
   * Resolve product ID from a recommendation object for add-to-cart.
   * Prefers woocommerceId (numeric WooCommerce product ID from API), then other numeric fields,
   * then falls back to id or variantId (may be UUID).
   * @param {object} rec - Recommendation object from bot response
   * @returns {number|string|null}
   */
  function ppGetWooProductId(rec) {
    if (!rec || typeof rec !== "object") return null;
    var raw =
      rec.woocommerceId != null
        ? rec.woocommerceId
        : rec.woo_product_id != null
          ? rec.woo_product_id
          : rec.product_id != null
            ? rec.product_id
            : rec.productId != null
              ? rec.productId
              : rec.variation_id != null
                ? rec.variation_id
                : rec.id != null
                  ? rec.id
                  : rec.variantId != null
                    ? rec.variantId
                    : null;
    if (raw == null || raw === "") return null;
    var num = Number(raw);
    if (num > 0 && isFinite(num)) return num;
    return typeof raw === "string" ? raw : String(raw);
  }

  /**
   * Add item to cart. Returns updated cart or null on error.
   * @param {number|string} productId - WooCommerce product/variation ID (numeric or string from recommendation)
   * @param {number} [quantity=1]
   * @param {Array<object>} [variation] - WooCommerce variation attributes array
   * @returns {Promise<object|null>}
   */
  function ppAddToCart(productId, quantity, variation) {
    quantity = quantity || 1;
    var id = productId;
    if (id == null || id === "") {
      ppWarn(
        "PickyPal: add to cart skipped — missing product ID in recommendation.",
      );
      return Promise.resolve(null);
    }
    if (typeof id === "number" && (id <= 0 || !isFinite(id))) {
      ppWarn("PickyPal: add to cart skipped — invalid product ID:", productId);
      return Promise.resolve(null);
    }
    if (typeof id === "string" && /^\d+$/.test(id)) id = parseInt(id, 10);
    var body = { id: id, quantity: quantity };
    if (Array.isArray(variation) && variation.length > 0) {
      body.variation = variation;
    }
    function doAddToCart() {
      var headers = { "Content-Type": "application/json" };
      var cartToken = ppGetCartTokenFromStorage();
      if (cartToken) {
        headers["Cart-Token"] = cartToken;
      } else {
        try {
          var cartNonce =
            (window.PickyPal && window.PickyPal._storeApiNonce) ||
            (window.PickyPal &&
              window.PickyPal.config &&
              window.PickyPal.config.cartNonce) ||
            (typeof window !== "undefined" && window.wc_store_api_nonce
              ? window.wc_store_api_nonce
              : null);
          if (cartNonce) {
            headers.Nonce = String(cartNonce);
          }
        } catch (e) {
          // ignore nonce resolution errors
        }
      }
      return fetch(PP_CART_API_BASE + "/cart/add-item", {
        method: "POST",
        headers: headers,
        credentials: "include",
        body: JSON.stringify(body),
      })
        .then(function (r) {
          return r
            .json()
            .catch(function () {
              return null;
            })
            .then(function (data) {
              if (r.ok) {
                var newCartToken = r.headers.get("Cart-Token");
                if (newCartToken) ppSetCartTokenInStorage(newCartToken);
                if (typeof window !== "undefined" && window.PickyPal) {
                  var newNonce =
                    r.headers.get("Nonce") ||
                    r.headers.get("X-WC-Store-API-Nonce");
                  if (newNonce) window.PickyPal._storeApiNonce = newNonce;
                }
              }
              if (!r.ok) {
                if (
                  r.status === 401 &&
                  data &&
                  data.code === "woocommerce_rest_missing_nonce"
                ) {
                  return ppGetCart().then(function () {
                    return doAddToCart();
                  });
                }
                if (data && data.data && data.data.cart) {
                  ppWarn("PickyPal: add to cart error", data);
                  ppUpdateCartState(data.data.cart);
                  return data.data.cart;
                }
                if (data && data.code) {
                  ppWarn(
                    "PickyPal: add to cart error",
                    data.code,
                    data.message || "",
                  );
                } else {
                  ppWarn("PickyPal: add to cart error", data);
                }
                return null;
              }
              ppUpdateCartState(data);
              return data || null;
            });
        })
        .catch(function (err) {
          ppWarn("PickyPal: add to cart failed", err);
          return null;
        });
    }
    return doAddToCart();
  }

  /**
   * Sum of all item quantities from cart.
   * @param {object} cart - Cart from getCart/addToCart
   * @returns {number}
   */
  function ppGetCartCount(cart) {
    if (!cart || !Array.isArray(cart.items)) return 0;
    return cart.items.reduce(function (sum, item) {
      return sum + (Number(item.quantity) || 0);
    }, 0);
  }

  /** Global click: open/close chat when toggle is clicked (works even if init throws later). */
  function bindToggleDelegation() {
    if (window._pickypalToggleBound) return;
    window._pickypalToggleBound = true;
    document.addEventListener("click", function (e) {
      if (!e.target || !e.target.closest) return;
      if (
        !e.target.closest(".pp-toggleWrap") &&
        !e.target.closest(".pp-toggleBtn")
      )
        return;
      var panel = document.getElementById("pickypal-chat-window");
      if (!panel) return;
      panel.classList.toggle("pp-open");
      var isOpen = panel.classList.contains("pp-open");
      panel.setAttribute("aria-hidden", isOpen ? "false" : "true");
      if (isOpen) {
        trackChatbotInteraction({ eventType: "chatbot_clicked" });
      }
    });
  }

  /**
   * Ensure widget stylesheets are present (WP enqueues them; standalone/test pages
   * may only load the JS — fall back to linking CSS next to this script).
   */
  function ensureWidgetStylesheets(config) {
    if (document.getElementById("pickypal-widget-css")) {
      return;
    }

    var widgetHref = "";
    var frontendHref = "";
    var assetsBase =
      config && config.assetsBaseUrl
        ? String(config.assetsBaseUrl).replace(/\/$/, "")
        : "";

    if (assetsBase) {
      // assets/images -> assets/css
      var cssBase = assetsBase.replace(/\/images\/?$/, "/css");
      if (cssBase === assetsBase) {
        cssBase = assetsBase.replace(/\/[^/]+\/?$/, "/css");
      }
      widgetHref = cssBase + "/pickypal-widget.css";
      frontendHref = cssBase + "/pickypal-frontend.css";
    } else if (document.currentScript && document.currentScript.src) {
      widgetHref = document.currentScript.src.replace(
        /\/js\/[^/]+\.js(\?.*)?$/i,
        "/css/pickypal-widget.css",
      );
      frontendHref = document.currentScript.src.replace(
        /\/js\/[^/]+\.js(\?.*)?$/i,
        "/css/pickypal-frontend.css",
      );
    } else {
      var scripts = document.getElementsByTagName("script");
      for (var i = scripts.length - 1; i >= 0; i--) {
        var src = scripts[i].src || "";
        if (/pickypal-widget\.js/i.test(src)) {
          widgetHref = src.replace(
            /\/js\/[^/]+\.js(\?.*)?$/i,
            "/css/pickypal-widget.css",
          );
          frontendHref = src.replace(
            /\/js\/[^/]+\.js(\?.*)?$/i,
            "/css/pickypal-frontend.css",
          );
          break;
        }
      }
    }

    if (!widgetHref) {
      return;
    }

    if (frontendHref && !document.getElementById("pickypal-frontend-css")) {
      var frontLink = document.createElement("link");
      frontLink.id = "pickypal-frontend-css";
      frontLink.rel = "stylesheet";
      frontLink.href = frontendHref;
      document.head.appendChild(frontLink);
    }

    var link = document.createElement("link");
    link.id = "pickypal-widget-css";
    link.rel = "stylesheet";
    link.href = widgetHref;
    document.head.appendChild(link);
  }

  function ensureWidgetReady(config) {
    ensureWidgetStylesheets(config);
    bindToggleDelegation();
  }

  window.PickyPal.init = function (config) {
    var domain =
      config.shopDomain && String(config.shopDomain).trim()
        ? String(config.shopDomain)
            .replace(/^https?:\/\//i, "")
            .replace(/^www\./, "")
            .trim()
        : typeof window !== "undefined" &&
            window.location &&
            window.location.host
          ? window.location.host
          : "";
    window.PickyPal.config = Object.assign({}, config, {
      shopDomain: domain || config.shopDomain,
    });
    ensureWidgetReady(window.PickyPal.config);
    var container = config.container || "#pickypal-chatbot-container";
    window.PickyPal.chatbotConfig = window.PickyPal.chatbotConfig || {};
    // Show UI immediately so the widget is visible without waiting for API; then load config in background.
    var runInitialLoad = function () {
      if (window.PickyPal._initialLoadPromise)
        return window.PickyPal._initialLoadPromise;

      var domain = window.PickyPal.config.shopDomain || "";
      // Hydrate theme from localStorage before rendering so UI does not flash default theme
      var storedTheme = ppLoadTheme(domain);
      if (storedTheme && typeof storedTheme === "object") {
        window.PickyPal.theme = storedTheme;
      }

      createChatbotUI(container);
      ppGetCart();

      // Apply hydrated or default theme to DOM immediately (before any API)
      applyThemeToDom();

      var stored = ppLoadChat(domain);
      var hasExistingChat =
        stored &&
        Array.isArray(stored.messages) &&
        stored.messages.length > 0 &&
        stored.chatLogId;
      if (hasExistingChat && !window.PickyPal.chatLogId) {
        window.PickyPal.chatLogId = stored.chatLogId;
      }

      var initPromise = hasExistingChat
        ? Promise.resolve(null)
        : fetchInitialize(window.PickyPal.config);

      window.PickyPal._initialLoadPromise = initPromise
        .then(function () {
          return fetchChatbotConfig(window.PickyPal.config.shopDomain);
        })
        .then(function (data) {
          var normalized = normalizeApiConfig(data) || data || {};
          window.PickyPal.chatbotConfig = normalized;
          if (data) {
            window.PickyPal.theme = mergeThemeFromApi(normalized);
            applyWelcomeConfig(normalized);
            if (domain) ppSaveTheme(domain, window.PickyPal.theme);
          }
        })
        .catch(function (err) {
          ppWarn("PickyPal: initial load failed", err);
        });
      window.PickyPal._sessionInitPromise = window.PickyPal._initialLoadPromise;
      return window.PickyPal._initialLoadPromise;
    };
    runInitialLoad();
    ppLog(
      "PickyPal Widget initialized for domain:",
      window.PickyPal.config.shopDomain,
    );
  };

  window.PickyPal.fetchChatbotConfig = fetchChatbotConfig;
  window.PickyPal.fetchInitialize = fetchInitialize;
  window.PickyPal.applyWelcomeConfig = applyWelcomeConfig;

  function createChatbotUI(containerSelector) {
    var containerEl = document.querySelector(containerSelector);
    if (!containerEl) {
      ppError("PickyPal: Container not found:", containerSelector);
      return;
    }
    ensureWidgetReady(window.PickyPal.config);
    // Use hydrated theme from localStorage if set (avoids default-theme flash on reload)
    var theme = window.PickyPal.theme;
    if (!theme || typeof theme !== "object") {
      theme = mergeThemeFromApi(window.PickyPal.chatbotConfig);
      if (window.PickyPal.initializeData)
        theme = mergeThemeFromApi(window.PickyPal.initializeData);
      window.PickyPal.theme = theme;
    }
    var config = window.PickyPal.config;
    function getTheme() {
      return window.PickyPal.theme || DEFAULT_THEME;
    }
    var gradientDir =
      (theme.gradientColor && theme.gradientColor.direction) || "90deg";
    var gradientStyle =
      "linear-gradient(" +
      gradientDir +
      "," +
      theme.gradientColor.start +
      " 0%," +
      theme.gradientColor.end +
      " 100%)";

    // —— Toggle button (matches ChatToggleButton) ——
    var toggleWrap = document.createElement("div");
    toggleWrap.className = "pp-toggleWrap";
    var glowDiv = document.createElement("div");
    glowDiv.className = "pp-toggleGlow";
    var rotatingWrap = document.createElement("div");
    rotatingWrap.className = "pp-rotatingWrap";
    rotatingWrap.style.border = "2px solid " + theme.primaryColor;
    var toggleBtn = document.createElement("button");
    toggleBtn.type = "button";
    toggleBtn.className = "pp-toggleBtn";
    toggleBtn.setAttribute(
      "aria-label",
      getI18n("openChatbot", "Open chatbot"),
    );
    var iconUrl = getAssetUrl(config, "Picky_Icon.png");
    toggleBtn.innerHTML =
      (iconUrl
        ? '<img src="' + iconUrl + '" alt="" class="pp-toggleIcon" />'
        : '<span class="pp-toggleIcon">💬</span>') +
      '<span class="pp-toggleLabel">' +
      getI18n("toggleLabel", TOGGLE_LABEL) +
      "</span>";
    rotatingWrap.appendChild(toggleBtn);
    toggleWrap.appendChild(glowDiv);
    toggleWrap.appendChild(rotatingWrap);
    containerEl.appendChild(toggleWrap);

    // —— Chat panel (matches ChatContainer) ——
    var outer = document.createElement("div");
    outer.className = "pp-fixedContainer";
    outer.id = "pickypal-chat-window";
    outer.style.background = gradientStyle;
    outer.style.setProperty("--pp-primary", theme.primaryColor);
    outer.style.setProperty("--pp-pill-bg", theme.pillBackground);
    outer.style.setProperty(
      "--pp-secondary",
      theme.secondaryColor || "#1a1a1a",
    );
    outer.style.setProperty(
      "--pp-scrollbar-thumb",
      theme.pillBackground || theme.backgroundColor || "#8070d4",
    );
    outer.setAttribute("aria-hidden", "true");

    var inner = document.createElement("div");
    inner.className = "pp-innerContainer";

    // Header (ChatHeader)
    var header = document.createElement("div");
    header.className = "pp-header";
    var resetBtn = document.createElement("button");
    resetBtn.className = "pp-resetBtn";
    resetBtn.innerHTML =
      '<svg class="pp-iconSm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></svg> ' +
      getI18n("restartChat", "Restart chat");
    resetBtn.style.visibility = "hidden";
    var closeBtn = document.createElement("button");
    closeBtn.className = "pp-closeBtn";
    closeBtn.setAttribute(
      "aria-label",
      getI18n("closeChatbot", "Close chatbot"),
    );
    closeBtn.innerHTML =
      '<svg class="pp-iconSm" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m6 9 6 6 6-6"/></svg>';
    header.appendChild(resetBtn);
    header.appendChild(closeBtn);
    inner.appendChild(header);
    outer.appendChild(inner);
    document.body.appendChild(outer);

    // Content area: welcome view OR messages view (built after panel is in DOM)
    var contentWrap = document.createElement("div");
    contentWrap.className = "pp-content";
    var welcomeView;
    var messagesView;
    try {
      welcomeView = buildWelcomeView(theme, config);
      messagesView = buildMessagesView(theme, config);
      contentWrap.appendChild(welcomeView);
      contentWrap.appendChild(messagesView);
      messagesView.style.display = "none";
    } catch (err) {
      ppError("PickyPal: Error building views", err);
      contentWrap.innerHTML =
        '<p class="pp-chat-loading-fallback">Chat loading...</p>';
    }
    inner.appendChild(contentWrap);

    // Close button: hide panel (toggle is handled by document delegation)
    closeBtn.addEventListener("click", function () {
      var panel = document.getElementById("pickypal-chat-window");
      if (panel) {
        panel.classList.remove("pp-open");
        panel.setAttribute("aria-hidden", "true");
      }
    });

    if (!welcomeView || !messagesView) return;

    // State
    var messages = [];
    var suggestions = [];
    var isLoading = false;
    var messagesContainer = messagesView.querySelector(".pp-messagesArea");
    var suggestionsRowEl = messagesView.querySelector(".pp-suggestionsRow");
    var inputWrapMessages = messagesView.querySelector(".pp-inputOuter");
    var textareaMessages = messagesView.querySelector(".pp-textarea");
    var sendBtnMessages = messagesView.querySelector(".pp-sendBtn");
    var welcomeInput = welcomeView.querySelector(".pp-textarea");
    var welcomeSend = welcomeView.querySelector(".pp-sendBtn");

    function showWelcome() {
      welcomeView.style.display = "flex";
      welcomeView.style.flexDirection = "column";
      messagesView.style.display = "none";
      resetBtn.style.visibility = "hidden";
    }
    function showMessages() {
      welcomeView.style.display = "none";
      messagesView.style.display = "flex";
      messagesView.style.flexDirection = "column";
      resetBtn.style.visibility = messages.length > 1 ? "visible" : "hidden";
    }
    function scrollMessagesToBottom() {
      messagesContainer.scrollTop = messagesContainer.scrollHeight;
    }

    function autoResizeTextarea(element) {
      if (
        !element ||
        !element.classList ||
        !element.classList.contains("pp-textarea")
      )
        return;
      element.style.height = "24px";
      var newHeight = Math.min(Math.max(element.scrollHeight, 24), 120);
      element.style.height = newHeight + "px";

      element.style.setProperty("height", "24px", "important");
      element.style.setProperty("height", newHeight + "px", "important");
      var inputContainer = element.closest(".pp-inputContainer");
      if (inputContainer) {
        if (newHeight > 40) {
          inputContainer.classList.add("pp-multiline");
        } else {
          inputContainer.classList.remove("pp-multiline");
        }
      }
    }

    function resetTextareaHeight(textareaEl) {
      if (!textareaEl) return;
      textareaEl.style.height = "";
      var inputContainer = textareaEl.closest(".pp-inputContainer");
      if (inputContainer) inputContainer.classList.remove("pp-multiline");
    }

    function addUserMessage(text) {
      var wrap = document.createElement("div");
      wrap.className = "pp-messageContainer user";
      var row = document.createElement("div");
      row.className = "pp-userRow";
      var bubble = document.createElement("div");
      bubble.className = "pp-userBubble";
      bubble.style.backgroundColor = getTheme().pillBackground;
      bubble.style.color = "#001d56";
      bubble.innerHTML = parseMarkdownToHtml(text);
      row.appendChild(bubble);
      wrap.appendChild(row);
      messagesContainer.appendChild(wrap);
      scrollMessagesToBottom();
    }
    function addBotMessage(text, options) {
      options = options || {};
      var wrap = document.createElement("div");
      wrap.className = "pp-messageContainer";
      var row = document.createElement("div");
      row.className = "pp-botRow";
      var avatar = document.createElement("div");
      avatar.className = "pp-botAvatar";
      var botImg = document.createElement("img");
      var botUrl = sanitizeUrl(getAssetUrl(config, "Bot.png"));
      botImg.className = "pp-botAvatarImg";
      botImg.alt = "Bot";
      if (botUrl && botUrl !== "#") botImg.src = botUrl;
      avatar.appendChild(botImg);
      var bubble = document.createElement("div");
      bubble.className = "pp-botBubble";
      bubble.innerHTML = parseMarkdownToHtml(text);
      row.appendChild(avatar);
      row.appendChild(bubble);
      wrap.appendChild(row);
      messagesContainer.appendChild(wrap);
      scrollMessagesToBottom();
    }

    // Restore persisted chat history (if present and not expired).
    // Restores text, product cards, and MCQ options from stored messages.
    function restorePersistedChat() {
      var domain = (config && config.shopDomain) || "";
      var restored = ppLoadChat(domain);
      if (
        !restored ||
        !Array.isArray(restored.messages) ||
        restored.messages.length === 0
      )
        return;

      if (restored.chatLogId && !window.PickyPal.chatLogId) {
        window.PickyPal.chatLogId = restored.chatLogId;
      }

      messages = restored.messages.slice(0);
      messagesContainer.innerHTML = "";
      var theme = getTheme();
      for (var i = 0; i < messages.length; i++) {
        var m = messages[i] || {};
        if (m.type === "user") {
          addUserMessage(String(m.text || ""));
        } else if (m.type === "bot") {
          var hasProducts = Array.isArray(m.products) && m.products.length > 0;
          var hasMcq = Array.isArray(m.mcqOptions) && m.mcqOptions.length > 0;
          if (hasProducts || hasMcq) {
            var syntheticData = {
              response: {
                content: m.text || "",
                products: m.products || [],
                recommendations: m.products || [],
                mcq_options: m.mcqOptions || [],
              },
            };
            renderBotResponse(
              messagesContainer,
              syntheticData,
              config,
              theme,
              setSuggestions,
              handleSend,
              scrollMessagesToBottom,
              { skipTypewriter: true },
            );
          } else {
            addBotMessage(String(m.text || ""));
          }
        }
      }
      showMessages();
      scrollMessagesToBottom();
    }
    function addThinkingIndicator() {
      var wrap = document.createElement("div");
      wrap.className = "pp-thinking";
      wrap.id = "pickypal-thinking";
      var avatar = document.createElement("div");
      avatar.className = "pp-botAvatar";
      var img = document.createElement("img");
      img.className = "pp-botAvatarImg";
      img.alt = "Bot";
      var u = sanitizeUrl(getAssetUrl(config, "Bot.png"));
      if (u && u !== "#") img.src = u;
      avatar.appendChild(img);
      var textSpan = document.createElement("span");
      textSpan.className = "pp-thinkingText";
      textSpan.textContent = getI18n("thinking", "Thinking...");
      wrap.appendChild(avatar);
      wrap.appendChild(textSpan);
      messagesContainer.appendChild(wrap);
      scrollMessagesToBottom();
    }
    function removeThinkingIndicator() {
      var el = document.getElementById("pickypal-thinking");
      if (el) el.remove();
    }
    function setSuggestions(list) {
      suggestions = Array.isArray(list) ? list : [];
      ppLog("suggestions are here", suggestions);
      suggestionsRowEl.innerHTML = "";
      var th = getTheme();
      suggestions.forEach(function (s) {
        var btn = document.createElement("button");
        btn.type = "button";
        btn.className = "pp-suggestionChip";
        btn.style.background = "#fff";
        btn.style.color = th.secondaryColor || "#1a1a1a";
        btn.style.border = "1.5px solid " + th.pillBackground;
        btn.textContent =
          typeof s === "string" ? s : s.text || s.label || String(s);
        btn.addEventListener("click", function () {
          btn.disabled = true;
          handleSend(btn.textContent);
        });
        suggestionsRowEl.appendChild(btn);
      });
    }

    function handleSend(text) {
      text = (typeof text === "string" ? text : "").trim();
      if (!text || isLoading) return;
      if (messages.length === 0) showMessages();
      addUserMessage(text);
      messages.push({
        id: "m_" + Date.now() + "_" + Math.random().toString(36).slice(2, 8),
        type: "user",
        text: text,
        timestamp: Date.now(),
      });
      ppSaveChat(config.shopDomain, {
        messages: messages,
        chatLogId: window.PickyPal.chatLogId || null,
      });
      resetBtn.style.visibility = messages.length > 1 ? "visible" : "hidden";

      isLoading = true;
      sendBtnMessages.disabled = true;
      if (textareaMessages) textareaMessages.disabled = true;
      addThinkingIndicator();

      sendMessageToBackend(text, function (err, data) {
        removeThinkingIndicator();
        isLoading = false;
        sendBtnMessages.disabled = false;
        if (textareaMessages) textareaMessages.disabled = false;
        if (err) {
          addBotMessage(
            getI18n(
              "somethingWrong",
              "Sorry, something went wrong. Please try again.",
            ),
          );
          messages.push({
            id:
              "m_" + Date.now() + "_" + Math.random().toString(36).slice(2, 8),
            type: "bot",
            text: getI18n(
              "somethingWrong",
              "Sorry, something went wrong. Please try again.",
            ),
            timestamp: Date.now(),
          });
          ppSaveChat(config.shopDomain, {
            messages: messages,
            chatLogId: window.PickyPal.chatLogId || null,
          });
          resetBtn.style.visibility =
            messages.length > 1 ? "visible" : "hidden";
          return;
        }
        var res =
          data.response && typeof data.response === "object"
            ? data.response
            : {};
        var recs = Array.isArray(res.recommendations)
          ? res.recommendations
          : Array.isArray(res.products)
            ? res.products
            : [];
        var hasRecs = recs.length > 0;
        var isReengage = data.reengage === true || data.reengage === "true";
        var renderOptions;
        if (isReengage && hasRecs && data.chatLogId) {
          renderOptions = {
            onRenderedComplete: function () {
              addThinkingIndicator();
              sendMessageToBackend(
                text,
                function (err2, data2) {
                  removeThinkingIndicator();
                  if (err2) return;
                  renderBotResponse(
                    messagesContainer,
                    data2,
                    config,
                    theme,
                    setSuggestions,
                    handleSend,
                    scrollMessagesToBottom,
                  );
                  scrollMessagesToBottom();

                  var botMsg2 = ppNormalizeBotDataToMessage(data2);
                  messages.push(botMsg2);
                  ppSaveChat(config.shopDomain, {
                    messages: messages,
                    chatLogId:
                      window.PickyPal.chatLogId ||
                      data.chatLogId ||
                      data2.chatLogId ||
                      null,
                  });
                  resetBtn.style.visibility =
                    messages.length > 1 ? "visible" : "hidden";
                },
                {
                  reengage: true,
                  chatLogId: data.chatLogId,
                },
              );
            },
          };
        }

        renderBotResponse(
          messagesContainer,
          data,
          config,
          theme,
          setSuggestions,
          handleSend,
          scrollMessagesToBottom,
          renderOptions,
        );
        scrollMessagesToBottom();

        // Persist bot response for reload continuity
        var botMsg = ppNormalizeBotDataToMessage(data);
        messages.push(botMsg);
        ppSaveChat(config.shopDomain, {
          messages: messages,
          chatLogId: window.PickyPal.chatLogId || data.chatLogId || null,
        });

        resetBtn.style.visibility = messages.length > 1 ? "visible" : "hidden";
      });
    }

    restorePersistedChat();

    // Welcome suggestion click (delegated so API-refreshed buttons work)
    welcomeView.addEventListener("click", function (e) {
      var btn = e.target.closest(".pp-suggestionBtn");
      if (!btn || !welcomeView.contains(btn)) return;
      var t = btn.getAttribute("data-text") || btn.textContent;
      handleSend(t);
    });
    function submitWelcomeInput() {
      var v =
        welcomeInput && welcomeInput.value ? welcomeInput.value.trim() : "";
      if (v) {
        handleSend(v);
        if (welcomeInput) {
          welcomeInput.value = "";
          resetTextareaHeight(welcomeInput);
        }
      }
    }
    if (welcomeSend) welcomeSend.addEventListener("click", submitWelcomeInput);
    if (welcomeInput) {
      welcomeInput.addEventListener("input", function () {
        autoResizeTextarea(welcomeInput);
      });
      welcomeInput.addEventListener("keydown", function (e) {
        if (e.key === "Enter" && !e.shiftKey) {
          e.preventDefault();
          submitWelcomeInput();
        }
      });
    }

    // Messages input
    function submitMessagesInput() {
      var v =
        textareaMessages && textareaMessages.value
          ? textareaMessages.value.trim()
          : "";
      if (v) {
        handleSend(v);
        if (textareaMessages) {
          textareaMessages.value = "";
          resetTextareaHeight(textareaMessages);
        }
      }
    }
    if (sendBtnMessages)
      sendBtnMessages.addEventListener("click", submitMessagesInput);
    if (textareaMessages) {
      textareaMessages.addEventListener("input", function () {
        autoResizeTextarea(textareaMessages);
      });
      textareaMessages.addEventListener("keydown", function (e) {
        if (e.key === "Enter" && !e.shiftKey) {
          e.preventDefault();
          submitMessagesInput();
        }
      });
    }

    if (resetBtn)
      resetBtn.addEventListener("click", function () {
        var domain =
          (window.PickyPal && window.PickyPal.config
            ? window.PickyPal.config.shopDomain
            : "") || "";
        if (domain) {
          ppClearChat(domain); // clears messages, chatLogId, timestamp, and chat_theme
        }
        try {
          var k = ppStorageKeys(domain);
          localStorage.removeItem(k.history);
          localStorage.removeItem(k.logId);
          localStorage.removeItem(k.ts);
          localStorage.removeItem(k.theme);
        } catch (e) {}
        window.location.reload();
      });
  }

  function shouldShowPoweredBy(config) {
    return !!(config && config.showPoweredBy);
  }

  function buildPoweredBySection(config, poweredByText) {
    if (!shouldShowPoweredBy(config)) {
      return null;
    }

    var poweredBy = document.createElement("div");
    poweredBy.className = "pp-poweredBySection";
    var link = document.createElement("a");
    link.href = "https://www.pickypal.co/";
    link.target = "_blank";
    link.rel = "noopener noreferrer";
    link.style.textDecoration = "none";
    link.style.color = "inherit";
    var row = document.createElement("div");
    row.className = "pp-poweredByRow";
    row.innerHTML =
      '<span class="pp-poweredByText">' + poweredByText + "</span>";
    var logoSmall = sanitizeUrl(getAssetUrl(config, "PickyPal_Logo.png"));
    if (logoSmall && logoSmall !== "#") {
      var img = document.createElement("img");
      img.src = logoSmall;
      img.alt = "PickyPal";
      img.className = "pp-poweredByLogo";
      img.onerror = function () {
        row.innerHTML =
          '<span class="pp-poweredByText">' +
          poweredByText +
          "</span> <span>PickyPal</span>";
      };
      row.appendChild(img);
    } else {
      row.innerHTML =
        '<span class="pp-poweredByText">' +
        poweredByText +
        "</span> <span>PickyPal</span>";
    }
    link.appendChild(row);
    poweredBy.appendChild(link);
    return poweredBy;
  }

  function buildWelcomeView(theme, config) {
    var wrap = document.createElement("div");
    wrap.className = "pp-welcomeWrap";
    var main = document.createElement("div");
    main.className = "pp-mainContent";
    var logoRow = document.createElement("div");
    logoRow.className = "pp-logoRow";
    var glow = document.createElement("div");
    glow.className = "pp-glowBg";
    glow.style.width = "120px";
    glow.style.height = "120px";
    glow.style.top = "-10px";
    glow.style.left = "50%";
    glow.style.transform = "translateX(-50%)";
    glow.style.opacity = "0.3";
    var logoImg = document.createElement("img");
    logoImg.className = "pp-logoImg";
    logoImg.alt = "Logo";
    setWelcomeLogoImage(logoImg, config, { allowFallback: false });
    logoRow.appendChild(glow);
    logoRow.appendChild(logoImg);
    main.appendChild(logoRow);
    var apiConfig =
      window.PickyPal.chatbotConfig || window.PickyPal.initializeData || {};
    var welcomeCopy = resolveWelcomeStrings(apiConfig);
    var titleEl = document.createElement("div");
    titleEl.className = "pp-welcomeTitle";
    titleEl.textContent = welcomeCopy.welcomeTitle;
    main.appendChild(titleEl);
    var suggSection = document.createElement("div");
    suggSection.className = "pp-suggestionsSection";
    var suggTitle = document.createElement("p");
    suggTitle.className = "pp-suggestionsTitle";
    suggTitle.style.color = theme.primaryColor;
    suggTitle.textContent = welcomeCopy.suggestionsTitle;
    suggSection.appendChild(suggTitle);
    var list = document.createElement("div");
    list.className = "pp-suggestionsList";
    populateWelcomeSuggestionsList(list, welcomeCopy.suggestions, theme);
    suggSection.appendChild(list);
    main.appendChild(suggSection);
    wrap.appendChild(main);
    var inputSection = document.createElement("div");
    inputSection.className = "pp-inputSection";
    var inputOuter = document.createElement("div");
    inputOuter.className = "pp-inputOuter";
    var inputContainer = document.createElement("div");
    inputContainer.className = "pp-inputContainer";
    inputContainer.style.borderColor = theme.primaryColor;
    var textarea = document.createElement("textarea");
    textarea.className = "pp-textarea";
    textarea.rows = 1;
    textarea.placeholder = welcomeCopy.placeholder;
    var sendBtn = document.createElement("button");
    sendBtn.type = "button";
    sendBtn.className = "pp-sendBtn";
    sendBtn.innerHTML =
      '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/></svg>';
    sendBtn.style.color = theme.primaryColor;
    inputContainer.appendChild(textarea);
    inputContainer.appendChild(sendBtn);
    inputOuter.appendChild(inputContainer);
    inputSection.appendChild(inputOuter);
    wrap.appendChild(inputSection);
    var poweredBy = buildPoweredBySection(config, welcomeCopy.poweredBy);
    if (poweredBy) {
      wrap.appendChild(poweredBy);
    }
    return wrap;
  }

  function buildMessagesView(theme, config) {
    var wrap = document.createElement("div");
    wrap.className = "pp-content";
    var messagesArea = document.createElement("div");
    messagesArea.className = "pp-messagesArea";
    var suggestionsRow = document.createElement("div");
    suggestionsRow.className = "pp-suggestionsRow";
    var footer = document.createElement("div");
    footer.className = "pp-footerWrap";
    var inputSection = document.createElement("div");
    inputSection.className = "pp-inputSection";
    var inputOuter = document.createElement("div");
    inputOuter.className = "pp-inputOuter";
    var inputContainer = document.createElement("div");
    inputContainer.className = "pp-inputContainer";
    inputContainer.style.borderColor = theme.primaryColor;
    var textarea = document.createElement("textarea");
    textarea.className = "pp-textarea";
    textarea.rows = 1;
    textarea.placeholder = getI18n("placeholder", PLACEHOLDER);
    var sendBtn = document.createElement("button");
    sendBtn.type = "button";
    sendBtn.className = "pp-sendBtn";
    sendBtn.innerHTML =
      '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/></svg>';
    sendBtn.style.color = theme.primaryColor;
    inputContainer.appendChild(textarea);
    inputContainer.appendChild(sendBtn);
    inputOuter.appendChild(inputContainer);
    inputSection.appendChild(inputOuter);
    var footerInner = document.createElement("div");
    footerInner.style.background = "#fff";
    footerInner.style.maxWidth = "100%";
    footerInner.style.boxSizing = "border-box";
    footerInner.appendChild(inputSection);
    var poweredByMsg = buildPoweredBySection(
      config,
      getI18n("poweredBy", POWERED_BY),
    );
    if (poweredByMsg) {
      poweredByMsg.style.background = "transparent";
      footerInner.appendChild(poweredByMsg);
    }
    footer.appendChild(footerInner);
    wrap.appendChild(messagesArea);
    wrap.appendChild(suggestionsRow);
    wrap.appendChild(footer);
    return wrap;
  }

  function sendMessageToBackend(message, done, options) {
    var config = window.PickyPal.config;
    if (!config.apiUrl && !config.proxyBaseUrl) {
      done(new Error("No API URL"));
      return;
    }
    options = options || {};
    function initThenSend() {
      if (options.reengage && options.chatLogId) {
        window.PickyPal.chatLogId = options.chatLogId;
        // Persist chatLogId for this domain for continuity
        ppSaveChat(config.shopDomain, {
          messages: [],
          chatLogId: window.PickyPal.chatLogId,
        });
        postMessage(done);
        return;
      }
      if (!window.PickyPal.chatLogId && window.PickyPal._sessionInitPromise) {
        window.PickyPal._sessionInitPromise
          .then(function () {
            postMessage(done);
          })
          .catch(function (err) {
            done(err || new Error("Failed to initialize"));
          });
      } else if (window.PickyPal.chatLogId) {
        postMessage(done);
      } else {
        done(new Error("Chat session not initialized"));
      }
    }
    function postMessage(cb) {
      var url = "";
      var headers = { "Content-Type": "application/json" };
      if (config.proxyBaseUrl && String(config.proxyBaseUrl).trim()) {
        url = String(config.proxyBaseUrl).replace(/\/$/, "") + "/chatbot";
        headers["X-WP-Nonce"] = config.nonce || "";
        headers["X-Shop-Domain"] = config.shopDomain || "";
      } else {
        url =
          config.apiUrl.replace(/\/$/, "") +
          "/woocommerce/chatbot?domain=" +
          encodeURIComponent(config.shopDomain || "");
        headers["X-Api-Key"] = config.apiKey || "";
        headers["X-Shop-Domain"] = config.shopDomain || "";
      }
      var body = {
        message: message,
        chatLogId: options.chatLogId || window.PickyPal.chatLogId,
        domain: config.shopDomain,
        sessionId: getSessionId(),
      };
      if (options.reengage === true) body.reengage = true;
      fetch(url, {
        method: "POST",
        headers: headers,
        body: JSON.stringify(body),
      })
        .then(function (r) {
          return r.json();
        })
        .then(function (data) {
          cb(null, data);
        })
        .catch(function (e) {
          cb(e);
        });
    }
    initThenSend();
  }

  function initializeSession(cb) {
    var config = window.PickyPal.config;
    if (!config.shopDomain || (!config.apiUrl && !config.proxyBaseUrl)) {
      cb(new Error("Missing config"), null);
      return;
    }
    var initRequest = buildInitializeRequest(config, getSessionId());
    fetch(initRequest.url, {
      method: "GET",
      headers: initRequest.headers,
    })
      .then(function (r) {
        return r.json();
      })
      .then(function (data) {
        if (!data.chatLogId) return cb(new Error("No chatLogId"), null);
        cb(null, data.chatLogId);
      })
      .catch(function (e) {
        cb(e, null);
      });
  }

  function getSessionId() {
    if (!window.PickyPal._sessionId) {
      window.PickyPal._sessionId =
        "session_" + Date.now() + "_" + Math.random().toString(36).slice(2, 11);
    }
    return window.PickyPal._sessionId;
  }

  /**
   * Typewriter effect: reveals text character by character (matches useTypewriter / ChatMessage).
   * @param {object} opts - { text, speed, startDelay, onTick(displayText), onProgress, onComplete }
   * @returns {function} cancel()
   */
  function runTypewriter(opts) {
    var text = opts.text || "";
    var speed = opts.speed != null ? opts.speed : 40;
    var startDelay = opts.startDelay != null ? opts.startDelay : 100;
    var onTick = opts.onTick || function () {};
    var onProgress = opts.onProgress || function () {};
    var onComplete = opts.onComplete || function () {};
    var cancelled = false;
    var timeoutId = null;
    function cancel() {
      cancelled = true;
      if (timeoutId != null) clearTimeout(timeoutId);
    }
    if (!text) {
      onComplete();
      return cancel;
    }
    var currentIndex = 0;
    timeoutId = setTimeout(function start() {
      if (cancelled) return;
      timeoutId = null;
      function tick() {
        if (cancelled) return;
        if (currentIndex >= text.length) {
          onComplete();
          return;
        }
        currentIndex += 1;
        var displayText = text.substring(0, currentIndex);
        onTick(displayText);
        if (onProgress) onProgress();
        if (currentIndex < text.length) timeoutId = setTimeout(tick, speed);
        else onComplete();
      }
      tick();
    }, startDelay);
    return cancel;
  }

  function renderBotResponse(
    messagesContainer,
    data,
    config,
    theme,
    setSuggestions,
    onSuggestionSend,
    scrollToBottom,
    options,
  ) {
    options = options || {};
    if (data.error) {
      var errText =
        typeof data.error === "string"
          ? data.error
          : data.details || getI18n("somethingWrong", "Something went wrong.");
      var wrap = document.createElement("div");
      wrap.className = "pp-messageContainer";
      var row = document.createElement("div");
      row.className = "pp-botRow";
      var avatar = document.createElement("div");
      avatar.className = "pp-botAvatar";
      var img = document.createElement("img");
      img.className = "pp-botAvatarImg";
      img.alt = "Bot";
      var u = sanitizeUrl(getAssetUrl(config, "Bot.png"));
      if (u && u !== "#") img.src = u;
      avatar.appendChild(img);
      var bubble = document.createElement("div");
      bubble.className = "pp-botBubble";
      bubble.innerHTML = parseMarkdownToHtml(errText);
      row.appendChild(avatar);
      row.appendChild(bubble);
      wrap.appendChild(row);
      messagesContainer.appendChild(wrap);
      return;
    }
    var res =
      data.response && typeof data.response === "object" ? data.response : {};
    var content =
      res.content != null
        ? res.content
        : data.response || data.message || "Sorry, I couldn't process that.";
    var text =
      typeof content === "string"
        ? content
        : (content && content.content) || String(content);
    var recommendations = Array.isArray(res.recommendations)
      ? res.recommendations
      : Array.isArray(res.products)
        ? res.products
        : [];
    var mcqOptions = Array.isArray(res.mcq_options) ? res.mcq_options : [];
    var th = window.PickyPal.theme || theme || DEFAULT_THEME;

    var wrap = document.createElement("div");
    wrap.className = "pp-messageContainer";
    var row = document.createElement("div");
    row.className = "pp-botRow";
    var avatar = document.createElement("div");
    avatar.className = "pp-botAvatar";
    var botImg = document.createElement("img");
    botImg.className = "pp-botAvatarImg";
    botImg.alt = "Bot";
    var botUrl = getAssetUrl(config, "Bot.png");
    if (botUrl) botImg.src = botUrl;
    avatar.appendChild(botImg);
    var bubble = document.createElement("div");
    bubble.className = "pp-botBubble";
    row.appendChild(avatar);
    row.appendChild(bubble);
    wrap.appendChild(row);

    var productSectionEl = null;
    var mcqWrapperEl = null;

    if (recommendations.length > 0) {
      var baseUrl =
        config.shopDomain && !config.shopDomain.startsWith("http")
          ? "https://" + config.shopDomain.replace(/^www\./, "")
          : config.shopDomain || "";
      var section = document.createElement("div");
      section.className = "pp-productSection";
      var carouselOuter = document.createElement("div");
      carouselOuter.className =
        "pp-productCarouselOuter" +
        (recommendations.length === 1 ? " pp-carouselSingle" : "");
      if (recommendations.length > 1) {
        var prevBtn = document.createElement("button");
        prevBtn.type = "button";
        prevBtn.className = "pp-carouselBtn pp-carouselBtnLeft";
        prevBtn.setAttribute(
          "aria-label",
          getI18n("scrollLeft", "Scroll left"),
        );
        prevBtn.innerHTML =
          '<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M15 18l-6-6 6-6"/></svg>';
        var nextBtn = document.createElement("button");
        nextBtn.type = "button";
        nextBtn.className = "pp-carouselBtn pp-carouselBtnRight";
        nextBtn.setAttribute(
          "aria-label",
          getI18n("scrollRight", "Scroll right"),
        );
        nextBtn.innerHTML =
          '<svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><path d="M9 18l6-6-6-6"/></svg>';
        carouselOuter.appendChild(prevBtn);
        carouselOuter.appendChild(nextBtn);
      }
      var carousel = document.createElement("div");
      carousel.className = "pp-productCarousel";
      carousel.setAttribute("role", "list");
      if (recommendations.length > 1) {
        var carouselEl = carousel;
        var prevBtnRef = carouselOuter.querySelector(".pp-carouselBtnLeft");
        var nextBtnRef = carouselOuter.querySelector(".pp-carouselBtnRight");
        if (prevBtnRef)
          prevBtnRef.addEventListener("click", function () {
            var w = carouselEl.querySelector(".pp-productCarouselItem");
            carouselEl.scrollBy({
              left: -(w ? w.offsetWidth + 16 : 276),
              behavior: "smooth",
            });
          });
        if (nextBtnRef)
          nextBtnRef.addEventListener("click", function () {
            var w = carouselEl.querySelector(".pp-productCarouselItem");
            carouselEl.scrollBy({
              left: w ? w.offsetWidth + 16 : 276,
              behavior: "smooth",
            });
          });
      }
      recommendations.forEach(function (rec, idx) {
        var handle = rec.handle || rec.id || "";
        var productUrl =
          rec.productUrl ||
          rec.url ||
          (baseUrl && handle
            ? baseUrl.replace(/\/$/, "") + "/products/" + handle
            : baseUrl
              ? baseUrl.replace(/\/$/, "") + "/" + (handle ? handle : "")
              : "#");
        if (rec.variantId && productUrl.indexOf("?") === -1)
          productUrl += "?variant=" + rec.variantId;
        var item = document.createElement("div");
        item.className = "pp-productCarouselItem pp-productItemVisible";
        item.style.animationDelay = 0.1 + idx * 0.1 + "s";
        var card = document.createElement("div");
        card.className = "pp-productCard";
        var productLink = document.createElement("a");
        productLink.href = sanitizeUrl(productUrl);
        productLink.target = "_blank";
        productLink.rel = "noopener noreferrer";
        productLink.style.textDecoration = "none";
        productLink.style.color = "inherit";
        productLink.addEventListener("click", function () {
          trackProductClick(rec.productId || rec.id || "");
        });
        var imgWrap = document.createElement("div");
        imgWrap.className = "pp-productCardImageWrap";
        if (rec.image) {
          var img = document.createElement("img");
          img.src = sanitizeUrl(rec.image);
          img.alt = escapeHtml(rec.title || "Product");
          img.loading = "lazy";
          img.className = "pp-productCardImage";
          imgWrap.appendChild(img);
        } else {
          var placeholder = document.createElement("div");
          placeholder.className = "pp-productCardImage";
          placeholder.style.background = "#f0f0f0";
          placeholder.style.minHeight = "140px";
          imgWrap.appendChild(placeholder);
        }
        var cartIcon = document.createElement("a");
        cartIcon.href = productUrl;
        cartIcon.target = "_blank";
        cartIcon.rel = "noopener noreferrer";
        cartIcon.className = "pp-productCardCartIcon";
        cartIcon.setAttribute(
          "aria-label",
          getI18n("addToCart", "Add to cart"),
        );
        cartIcon.style.background = th.primaryColor || "#22c55e";
        cartIcon.addEventListener("click", function () {
          trackProductClick(rec.productId || rec.id || "");
        });
        cartIcon.innerHTML =
          '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="9" cy="21" r="1"/><circle cx="20" cy="21" r="1"/><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"/></svg>';
        imgWrap.appendChild(cartIcon);
        productLink.appendChild(imgWrap);
        card.appendChild(productLink);
        var details = document.createElement("div");
        details.className = "pp-productCardDetails";
        if (rec.productType || rec.vendor) {
          var typeEl = document.createElement("div");
          typeEl.className = "pp-productCardType";
          typeEl.textContent = rec.productType || rec.vendor || "";
          details.appendChild(typeEl);
        }
        var titleEl = document.createElement("h3");
        titleEl.className = "pp-productCardTitle";
        titleEl.style.color = th.primaryColor || "#22c55e";
        titleEl.textContent = rec.title || "Product";
        details.appendChild(titleEl);
        var bottom = document.createElement("div");
        bottom.className = "pp-productCardBottom";
        var priceWrap = document.createElement("div");
        priceWrap.className = "pp-productCardPriceWrap";
        if (rec.originalPrice && rec.salePrice) {
          var strike = document.createElement("span");
          strike.className = "pp-productCardPriceStrike";
          strike.textContent = rec.originalPrice;
          priceWrap.appendChild(strike);
          var sale = document.createElement("span");
          sale.className = "pp-productCardPrice";
          sale.textContent = rec.salePrice;
          priceWrap.appendChild(sale);
        } else {
          var priceEl = document.createElement("span");
          priceEl.className = "pp-productCardPrice";
          priceEl.textContent = rec.salePrice || rec.price || "";
          priceWrap.appendChild(priceEl);
        }
        bottom.appendChild(priceWrap);
        var addToCartBtn = document.createElement("button");
        addToCartBtn.type = "button";
        addToCartBtn.className = "pp-productCardAddToCart";
        addToCartBtn.textContent = getI18n("addToCart", "Add to Cart");
        addToCartBtn.style.background = th.primaryColor || "#22c55e";
        (function (btn, productId, rec) {
          if (!productId) {
            btn.style.display = "none";
            return;
          }
          btn.addEventListener("click", function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (!productId || btn.disabled) return;
            btn.disabled = true;
            var prevText = btn.textContent;
            btn.textContent = getI18n("addingToCart", "Adding…");
            var variation =
              rec && Array.isArray(rec.variation) ? rec.variation : undefined;
            ppAddToCart(productId, 1, variation).then(function () {
              btn.disabled = false;
              btn.textContent = prevText;
            });
          });
        })(addToCartBtn, ppGetWooProductId(rec), rec);
        bottom.appendChild(addToCartBtn);
        details.appendChild(bottom);
        card.appendChild(details);
        item.appendChild(card);
        carousel.appendChild(item);
      });
      carouselOuter.appendChild(carousel);
      section.appendChild(carouselOuter);
      setTimeout(function () {
        section.classList.add("pp-productVisible");
      }, 100);
      productSectionEl = section;
    }

    if (mcqOptions.length > 0) {
      var mcqWrapper = document.createElement("div");
      mcqWrapper.className = "pp-mcqWrapper";
      var optionsRow = document.createElement("div");
      optionsRow.className = "pp-mcqOptionsRow";
      var primaryColor = th.primaryColor || "#d27006";
      mcqOptions.forEach(function (option, index) {
        var label =
          typeof option === "string"
            ? option
            : option.label || option.text || String(option);
        var btn = document.createElement("button");
        btn.type = "button";
        btn.className = "pp-mcqOptionBtn";
        btn.style.border = "1.5px solid " + primaryColor;
        btn.style.color = primaryColor;
        btn.style.setProperty("--theme-color", primaryColor);
        btn.innerHTML = parseMarkdownToHtml(label);
        btn.addEventListener("click", function () {
          btn.disabled = true;
          btn.style.background = primaryColor;
          btn.style.color = "#fff";
          btn.style.borderColor = primaryColor;
          onSuggestionSend(label);
        });
        btn.addEventListener("mouseenter", function () {
          if (!btn.disabled) {
            btn.style.background = primaryColor;
            btn.style.color = "#fff";
            btn.style.borderColor = primaryColor;
          }
        });
        btn.addEventListener("mouseleave", function () {
          if (!btn.disabled) {
            btn.style.background = "#fff";
            btn.style.color = primaryColor;
            btn.style.borderColor = primaryColor;
          }
        });
        optionsRow.appendChild(btn);
      });
      mcqWrapper.appendChild(optionsRow);
      setTimeout(function () {
        mcqWrapper.classList.add("pp-mcqVisible");
      }, 100);
      mcqWrapperEl = mcqWrapper;
    }

    messagesContainer.appendChild(wrap);

    function finishMessage() {
      if (productSectionEl) wrap.appendChild(productSectionEl);
      if (mcqWrapperEl) wrap.appendChild(mcqWrapperEl);
      if (scrollToBottom) scrollToBottom();
      if (res.suggestions && res.suggestions.length)
        setSuggestions(res.suggestions);
      if (
        options.onRenderedComplete &&
        typeof options.onRenderedComplete === "function"
      )
        options.onRenderedComplete();
    }

    if (options.skipTypewriter) {
      bubble.innerHTML = parseMarkdownToHtml(text);
      if (scrollToBottom) scrollToBottom();
      finishMessage();
    } else {
      runTypewriter({
        text: text,
        speed: 10,
        startDelay: 50,
        onTick: function (displayText) {
          bubble.innerHTML = parseMarkdownToHtml(displayText);
          if (scrollToBottom) scrollToBottom();
        },
        onProgress: function () {
          if (scrollToBottom) scrollToBottom();
        },
        onComplete: finishMessage,
      });
    }
  }

  function escapeHtml(text) {
    var div = document.createElement("div");
    div.textContent = text == null ? "" : text;
    return div.innerHTML;
  }

  /**
   * Validate a CSS color value. Accepts #hex, rgb(), rgba() only.
   * Returns fallback for anything else to prevent CSS injection.
   */
  function sanitizeCssColor(value, fallback) {
    if (typeof value !== "string") return fallback;
    var cleaned = value.trim();
    if (/^#[0-9a-fA-F]{3,6}$/.test(cleaned)) return cleaned;
    if (/^rgba?\(\s*\d{1,3}\s*,\s*\d{1,3}\s*,\s*\d{1,3}(\s*,\s*[\d.]+)?\s*\)$/.test(cleaned)) return cleaned;
    return fallback;
  }

  /**
   * Validate a CSS gradient direction. Only numeric deg values are allowed.
   * Returns fallback for anything else to prevent CSS injection.
   */
  function sanitizeCssDirection(value, fallback) {
    if (typeof value !== "string") return fallback;
    if (/^\d+deg$/.test(value.trim())) return value.trim();
    return fallback;
  }

  /**
   * Validate a URL — allow http/https and root-relative paths (/...); block
   * javascript:, data:, vbscript:, and protocol-relative (//...) schemes.
   */
  function sanitizeUrl(url) {
    if (typeof url !== "string") return "#";
    var trimmed = url.trim();
    if (/^(javascript|data|vbscript):/i.test(trimmed)) return "#";
    if (/^https?:\/\//i.test(trimmed)) return trimmed;
    // Allow root-relative paths used for bundled plugin assets (e.g. /wp-content/plugins/...)
    if (/^\/[^/]/i.test(trimmed)) return trimmed;
    return "#";
  }

  /**
   * Parse markdown to safe HTML (bold **, italic *, numbered/unordered lists, paragraphs).
   * XSS-safe; works with partial text (typewriter). Use for bot message bubbles.
   */
  function parseMarkdownToHtml(text) {
    if (text == null || typeof text !== "string") text = "";
    var escaped = escapeHtml(text);
    var lines = escaped.split(/\r?\n/);
    var NUM_LIST_REGEX = /^(\d+)\.\s/;
    var UL_REGEX = /^([-*])\s/;

    function parseInline(escapedText) {
      var out = [];
      var s = escapedText;
      var i = 0;
      while (i < s.length) {
        if (s.slice(i, i + 2) === "**") {
          var boldEnd = s.indexOf("**", i + 2);
          if (boldEnd !== -1) {
            out.push({ type: "bold", value: s.slice(i + 2, boldEnd) });
            i = boldEnd + 2;
            continue;
          }
          out.push({ type: "text", value: "**" });
          i += 2;
          continue;
        }
        if (s[i] === "*" && s.slice(i, i + 2) !== "**") {
          var nextStar = s.indexOf("*", i + 1);
          if (nextStar !== -1 && s.slice(nextStar, nextStar + 2) !== "**") {
            out.push({ type: "italic", value: s.slice(i + 1, nextStar) });
            i = nextStar + 1;
            continue;
          }
          out.push({ type: "text", value: "*" });
          i += 1;
          continue;
        }
        var next = s.indexOf("*", i);
        if (next === -1) {
          out.push({ type: "text", value: s.slice(i) });
          break;
        }
        out.push({ type: "text", value: s.slice(i, next) });
        i = next;
      }
      return out;
    }

    function inlineToHtml(segments) {
      return segments
        .map(function (seg) {
          if (seg.type === "bold") return "<strong>" + seg.value + "</strong>";
          if (seg.type === "italic") return "<em>" + seg.value + "</em>";
          return seg.value;
        })
        .join("");
    }

    function blockify(linesArr) {
      var blocks = [];
      var idx = 0;
      while (idx < linesArr.length) {
        var line = linesArr[idx];
        if (line.trim() === "") {
          idx++;
          continue;
        }
        if (NUM_LIST_REGEX.test(line)) {
          var numLines = [];
          while (
            idx < linesArr.length &&
            (linesArr[idx].trim() === "" || NUM_LIST_REGEX.test(linesArr[idx]))
          ) {
            if (linesArr[idx].trim() !== "") numLines.push(linesArr[idx]);
            idx++;
          }
          blocks.push({ type: "numbered", lines: numLines });
          continue;
        }
        if (UL_REGEX.test(line)) {
          var ulLines = [];
          while (
            idx < linesArr.length &&
            (linesArr[idx].trim() === "" || UL_REGEX.test(linesArr[idx]))
          ) {
            if (linesArr[idx].trim() !== "") ulLines.push(linesArr[idx]);
            idx++;
          }
          blocks.push({ type: "unordered", lines: ulLines });
          continue;
        }
        var paraLines = [];
        while (
          idx < linesArr.length &&
          linesArr[idx].trim() !== "" &&
          !NUM_LIST_REGEX.test(linesArr[idx]) &&
          !UL_REGEX.test(linesArr[idx])
        ) {
          paraLines.push(linesArr[idx]);
          idx++;
        }
        blocks.push({ type: "paragraph", lines: paraLines });
      }
      return blocks;
    }

    var blocks = blockify(lines);
    var html = blocks
      .map(function (block) {
        if (block.type === "paragraph") {
          var paraText = block.lines.join(" ");
          return "<p>" + inlineToHtml(parseInline(paraText)) + "</p>";
        }
        if (block.type === "numbered") {
          var items = block.lines
            .map(function (line) {
              var content = line.replace(NUM_LIST_REGEX, "");
              return "<li>" + inlineToHtml(parseInline(content)) + "</li>";
            })
            .join("");
          return "<ol>" + items + "</ol>";
        }
        if (block.type === "unordered") {
          var ulItems = block.lines
            .map(function (line) {
              var content = line.replace(UL_REGEX, "");
              return "<li>" + inlineToHtml(parseInline(content)) + "</li>";
            })
            .join("");
          return "<ul>" + ulItems + "</ul>";
        }
        return "";
      })
      .join("");
    return html;
  }

  ppLog("PickyPal Widget loaded. window.PickyPal:", window.PickyPal);
})();
