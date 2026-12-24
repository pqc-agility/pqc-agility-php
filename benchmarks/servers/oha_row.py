"""One CSV line from oha's JSON summary (stdin). Arguments: server, versions, connections,
repetition, wrong answers, server memory in MiB."""
import json
import sys

j = json.load(sys.stdin)
p = j["latencyPercentiles"]
codes = j.get("statusCodeDistribution", {})
# Requests still running when the time is up are cancelled by oha ("aborted due to deadline"):
# not errors of the server.
errors = sum(v for k, v in j.get("errorDistribution", {}).items() if "deadline" not in k)


def ms(k):
    return f"{(p.get(k) or 0) * 1000:.1f}"


server, versions, connections, repetition, wrong, memory = sys.argv[1:7]
# Only answered requests count: oha's requestsPerSec includes failed ones.
ok_per_second = codes.get("200", 0) / j["summary"]["total"]
print(",".join([server, versions, connections, repetition, f"{ok_per_second:.0f}",
                ms("p50"), ms("p95"), ms("p99"), str(sum(v for k, v in codes.items() if k != "200")),
                str(errors), wrong, memory]))
