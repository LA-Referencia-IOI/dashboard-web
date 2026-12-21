$(function () {
  $.ajaxSetup({
    headers: {
      "X-CSRF-TOKEN": $('meta[name="csrf-token"]').attr("content"),
    },
  });

  $('[data-toggle="tooltip"]').tooltip();
  $("form.areyousure").areYouSure({
    message: "You have unsaved changes. Leave this page?",
  });

  // Bootstrap provides the button that opened the dialog on each attempt.
  $("#confirm-delete")
    .on("show.bs.modal", function (event) {
      const button = event.relatedTarget;
      if (!button || !button.dataset.deleteUrl || !button.dataset.deleteLabel) {
        event.preventDefault();
        return;
      }

      this.querySelector("form").action = button.dataset.deleteUrl;
      this.querySelector("#delete-label").textContent = button.dataset.deleteLabel;
      this.querySelector('button[type="submit"]').disabled = false;
    })
    .on("hidden.bs.modal", function () {
      this.querySelector("form").removeAttribute("action");
      this.querySelector("#delete-label").textContent = "";
      this.querySelector('button[type="submit"]').disabled = true;
    });
});

function changeMenu() {
  $.post($("body").data("menu-url"));
}

function uploadImage(form) {
  $.LoadingOverlay("show", {
    imageColor: "#ccc",
    text: "Uploading image…",
    textColor: "#ccc",
  });

  setTimeout(() => {
    $(form).submit();
  }, 1000);
}
