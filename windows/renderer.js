const servers = ["Auto best (recommended)","Germany — Frankfurt","United Kingdom — London",
"Israel — Tel Aviv","United States — New Jersey","United States — Los Angeles","Singapore"];
const box = document.getElementById("servers");
servers.forEach((name, i) => {
  const label = document.createElement("label");
  const radio = document.createElement("input");
  radio.type = "radio"; radio.name = "server"; radio.checked = (localStorage.server || "0") == i;
  radio.onchange = () => localStorage.server = i;
  label.append(radio, " " + name + " (launching soon)");
  box.append(label);
});
document.getElementById("play").onclick = () => {
  document.getElementById("status").textContent = "Servers launching soon — not connected yet";
  alert("AllCraft VPN servers are not live yet, so there is no tunnel to connect to. We will not fake a connection.");
};
document.querySelectorAll("[data-pref]").forEach(el => {
  el.checked = localStorage[el.dataset.pref] === "1";
  el.onchange = () => localStorage[el.dataset.pref] = el.checked ? "1" : "0";
});
document.getElementById("signout").onclick = () => { localStorage.clear(); location.reload(); };
