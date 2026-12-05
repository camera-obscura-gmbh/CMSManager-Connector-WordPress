from pathlib import Path
import json
import sys
from jsonschema import Draft7Validator

schema = json.loads((Path(__file__).resolve().parents[1] / "api/status-v1.schema.json").read_text(encoding="utf-8"))
payload = json.loads(Path(sys.argv[1]).read_text(encoding="utf-8"))
Draft7Validator(schema).validate(payload)
