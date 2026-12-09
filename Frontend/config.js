// Configuration automatique de l'URL du backend :
// - En développement local (Live Server / Vite sur localhost ou 127.0.0.1) -> backend PHP sur le port 8000
// - En production sur Render (ou Docker) -> même origine sous /api
(() => {
  const localDevPorts = ["5500", "5501", "3000", "5173", "4173"];
  const isLocalHost = location.hostname === "localhost" || location.hostname === "127.0.0.1";

  if (location.protocol === "file:") {
    window.SEKOU_API_URL = "http://localhost:8000";
  } else if (isLocalHost && localDevPorts.includes(location.port)) {
    window.SEKOU_API_URL = `${location.protocol}//${location.hostname}:8000`;
  } else if (isLocalHost && location.port === "8000") {
    window.SEKOU_API_URL = "";
  } else {
    window.SEKOU_API_URL = "/api";
  }
})();
