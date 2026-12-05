// Minimal Word-style formatting toolbar for the description editor.
// No external library: a contenteditable div + document.execCommand for
// bold/italic/underline/lists, synced into a hidden input before submit.
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('.rte').forEach(function (wrap) {
    var toolbar = wrap.querySelector('.rte-toolbar');
    var editor = wrap.querySelector('.rte-editor');
    var hidden = wrap.querySelector('input[type=hidden]');
    if (!toolbar || !editor || !hidden) return;

    if (hidden.value) {
      editor.innerHTML = hidden.value;
    }

    toolbar.querySelectorAll('button').forEach(function (btn) {
      btn.addEventListener('click', function (e) {
        e.preventDefault();
        document.execCommand(btn.getAttribute('data-cmd'), false, null);
        editor.focus();
      });
    });

    var form = wrap.closest('form');
    if (form) {
      form.addEventListener('submit', function () {
        hidden.value = editor.innerHTML;
      });
    }
  });
});
