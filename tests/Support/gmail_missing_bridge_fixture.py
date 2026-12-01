"""Serve one real bridge request with offline Gmail metadata and a private ledger."""
import json
from pathlib import Path
import sys

sys.path.insert(0, str(Path(__file__).resolve().parents[1]))
from gmail_draft_bridge_test import bridge, FakeClient


root = Path(sys.argv[1])
attempt = json.loads(sys.argv[2])
sent_count = int(sys.argv[3])
bridge.private_directory(root)
(root / ".local").mkdir()
client = FakeClient()
coordinator = bridge.Coordinator(root, attempt["account"], root / "receipts", client_factory=lambda: client,
                                 helper_receipt_dir=root / "helper")
row = coordinator.ledger.reserve(attempt | {"body": "Offline fixture"})
coordinator.ledger.update(row, "verified_marked", draft_id=attempt["draft_id"], message_id=attempt["message_id"])
for index in range(sent_count):
    ident = f"new-gmail-id-{index}"
    client.tracking.recipient_subject_matches.add(ident)
    client.tracking.messages[ident] = {
        "id": ident, "threadId": "sent-thread", "labelIds": ["SENT"], "internalDate": str(row["created_at"] * 1000),
        "payload": {"headers": [{"name": "Message-ID", "value": f"<rewritten-{index}@example.org>"},
                                {"name": "To", "value": row["recipient"]},
                                {"name": "Subject", "value": row["subject"]}]},
    }
with bridge.Server(str(root / "bridge.sock"), bridge.Handler) as server:
    server.coordinator = coordinator
    print("ready", flush=True)
    server.handle_request()
