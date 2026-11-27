{
  "timestampUtc": "2026-02-18T12:53:42Z",
  "epoch": 1771419222,
  "host": "app01.l1.herzstiftung.de",
  "overall": {
    "health": "ERROR",
    "exitCode": 2
  },
  "checks": {
    "services": {
      "health": "ERROR",
      "items": {
    "dhs_adapter_stage.service": {
      "status": "active",
      "health": "OK"
    },    "dhs_adapter_live.service": {
      "status": "failed",
      "health": "ERROR"
    }
      }
    },
    "directories": {
      "health": "ERROR",
      "items": {
    "/data/app/dhs-adapter": {
      "exists": false,
      "health": "ERROR"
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
      "usedPercent": 42,
      "health": "OK"
    },    "/data": {
      "usedPercent": 42,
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
    "usedPercent": 67,
    "health": "OK"
  }
    }
  }
}
