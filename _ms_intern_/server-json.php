{
  "timestampUtc": "2026-07-18T00:12:01Z",
  "epoch": 1784333521,
  "host": "app01.l1.herzstiftung.de",
  "overall": {
    "health": "OK",
    "exitCode": 0
  },
  "checks": {
    "services": {
      "health": "OK",
      "items": {
    "dhs_adapter_stage.service": {
      "status": "active",
      "health": "OK"
    },    "dhs_adapter_live.service": {
      "status": "active",
      "health": "OK"
    }
      }
    },
    "directories": {
      "health": "OK",
      "items": {
    "/data/app/dhs_adapter": {
      "exists": true,
      "health": "OK"
    },    "/data/app/vhosts/adapter": {
      "exists": true,
      "health": "OK"
    }
      }
    },
    "disk": {
      "health": "OK",
      "thresholds": {
        "warnPercent": 80,
        "errorPercent": 90
      },
      "mounts": {
    "/": {
      "usedPercent": 70,
      "health": "OK"
    },    "/data": {
      "usedPercent": 70,
      "health": "OK"
    }
      }
    },
    "memory": {
      "thresholds": {
        "warnPercent": 80,
        "errorPercent": 90
      },
      "data":   {
    "usedPercent": 78,
    "health": "OK"
  }
    }
  }
}
