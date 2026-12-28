"""Collect passive scan results from the local ephemeral ZAP instance."""
import json
import time
from pathlib import Path

import requests

api = "http://127.0.0.1:8090/JSON/"
for _ in range(120):
    result = requests.get(api + "pscan/view/recordsToScan/", timeout=10)
    result.raise_for_status()
    if int(result.json()["recordsToScan"]) == 0:
        break
    time.sleep(2)
else:
    raise RuntimeError("ZAP passive scan did not finish")
response = requests.get(api + "core/view/alerts/", params={"count": 10000}, timeout=30)
response.raise_for_status()
alerts = response.json()["alerts"]
# Do not store request or response bodies, cookies or credentials.
safe = [{k: a.get(k) for k in ("alert", "risk", "confidence", "pluginId", "url", "solution")}
        for a in alerts if "/apps/worktracker/" in a.get("url", "")]
Path("reports").mkdir(exist_ok=True)
Path("reports/zap-worktracker.json").write_text(json.dumps(safe, indent=2))
print(f"ZAP Work Tracker alerts: {len(safe)}")
assert not any(a["risk"] == "High" for a in safe), "High-risk ZAP alerts require triage"
