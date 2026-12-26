const { shell } = require("electron");
window.addEventListener("DOMContentLoaded", () => {
  document.querySelectorAll("a[target=_blank]").forEach(a =>
    a.addEventListener("click", e => { e.preventDefault(); shell.openExternal(a.href); }));
});
