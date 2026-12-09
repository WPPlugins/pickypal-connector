(function ($) {
  "use strict";

  var FOCUSABLE =
    'a[href],button:not([disabled]),input:not([disabled]),textarea:not([disabled]),select:not([disabled]),[tabindex]:not([tabindex="-1"])';
  var $lastFocus = null;

  function openModal($modal) {
    $lastFocus = $(document.activeElement);
    $modal.fadeIn(150, function () {
      $modal
        .find("#" + $modal.attr("id") + "-box")
        .removeAttr("aria-hidden");
      var $first = $modal.find(FOCUSABLE).first();
      if ($first.length) {
        $first.trigger("focus");
      }
    });
  }

  function closeModal($modal) {
    $modal.fadeOut(150, function () {
      $modal
        .find("#" + $modal.attr("id") + "-box")
        .attr("aria-hidden", "true");
    });
    if ($lastFocus && $lastFocus.length) {
      $lastFocus.trigger("focus");
    }
  }

  function trapFocus($modal, e) {
    var $focusable = $modal.find(FOCUSABLE);
    var $first = $focusable.first();
    var $last = $focusable.last();
    if (e.shiftKey) {
      if (document.activeElement === $first[0]) {
        e.preventDefault();
        $last.trigger("focus");
      }
    } else if (document.activeElement === $last[0]) {
      e.preventDefault();
      $first.trigger("focus");
    }
  }

  $(document).on("click", "#pickypal-open-modal", function (e) {
    e.preventDefault();
    openModal($("#pickypal-consent-modal"));
  });

  $(document).on(
    "click",
    "#pickypal-modal-cancel, #pickypal-modal-overlay",
    function () {
      closeModal($("#pickypal-consent-modal"));
    }
  );

  $(document).on("click", "#pickypal-modal-box", function (e) {
    e.stopPropagation();
  });

  $(document).on("keydown", "#pickypal-consent-modal", function (e) {
    if (e.key === "Escape") {
      closeModal($(this));
      return;
    }
    if (e.key === "Tab") {
      trapFocus($(this), e);
    }
  });

  $(document).on("click", "#pickypal-modal-confirm", function () {
    var $btn = $(this);
    $btn.prop("disabled", true).text(pickypalAdmin.connecting);

    $.ajax({
      url: ajaxurl,
      method: "POST",
      data: {
        action: "pickypal_connect_store",
        nonce: pickypalAdmin.nonce,
        consent: "1",
      },
      success: function (res) {
        if (res.success) {
          closeModal($("#pickypal-consent-modal"));
          window.location.reload();
        } else {
          $btn.prop("disabled", false).text(pickypalAdmin.agreeConnect);
          $("#pickypal-modal-error")
            .text(
              res.data && res.data.message
                ? res.data.message
                : pickypalAdmin.errorGeneric
            )
            .show();
        }
      },
      error: function () {
        $btn.prop("disabled", false).text(pickypalAdmin.agreeConnect);
        $("#pickypal-modal-error").text(pickypalAdmin.errorGeneric).show();
      },
    });
  });

  $(document).on("click", "#pickypal-disconnect", function () {
    $("#pickypal-disconnect-modal-error").hide().text("");
    $("#pickypal-disconnect-modal-confirm")
      .prop("disabled", false)
      .text(pickypalAdmin.disconnectConfirmBtn);
    openModal($("#pickypal-disconnect-modal"));
  });

  $(document).on(
    "click",
    "#pickypal-disconnect-modal-cancel, #pickypal-disconnect-modal-overlay",
    function () {
      closeModal($("#pickypal-disconnect-modal"));
    }
  );

  $(document).on("click", "#pickypal-disconnect-modal-box", function (e) {
    e.stopPropagation();
  });

  $(document).on("keydown", "#pickypal-disconnect-modal", function (e) {
    if (e.key === "Escape") {
      closeModal($(this));
      return;
    }
    if (e.key === "Tab") {
      trapFocus($(this), e);
    }
  });

  $(document).on("click", "#pickypal-disconnect-modal-confirm", function () {
    var $btn = $(this);
    $btn.prop("disabled", true).text(pickypalAdmin.disconnecting);
    $("#pickypal-disconnect-modal-error").hide().text("");

    $.ajax({
      url: ajaxurl,
      method: "POST",
      data: {
        action: "pickypal_disconnect_store",
        nonce: pickypalAdmin.disconnectNonce,
      },
      success: function (res) {
        if (res.success) {
          window.location.reload();
        } else {
          $btn.prop("disabled", false).text(pickypalAdmin.disconnectConfirmBtn);
          $("#pickypal-disconnect-modal-error")
            .text(
              res.data && res.data.message
                ? res.data.message
                : pickypalAdmin.errorGeneric
            )
            .show();
        }
      },
      error: function () {
        $btn.prop("disabled", false).text(pickypalAdmin.disconnectConfirmBtn);
        $("#pickypal-disconnect-modal-error")
          .text(pickypalAdmin.errorGeneric)
          .show();
      },
    });
  });
})(jQuery);
