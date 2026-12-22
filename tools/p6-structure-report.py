#!/usr/bin/env python3
"""Release only candidates proven by the strict, editor and WordPress save checks.

All input and output is local audit evidence. No database or network operations.
"""
import collections
import csv
import difflib
import hashlib
import json
import os
from pathlib import Path
import sys


def read_jsonl(path):
    with path.open(encoding="utf-8") as stream:
        yield from map(json.loads, stream)


def digest(data):
    return hashlib.sha256(data).hexdigest()


def write_jsonl(path, records):
    with path.open("w", encoding="utf-8") as stream:
        for record in records:
            stream.write(json.dumps(record, ensure_ascii=False, separators=(",", ":")) + "\n")


def verify_patches(before, after, patches):
    """Reconstruct in both directions using exact UTF-8 byte intervals."""
    cursor = 0
    parts = []
    reverse = []
    output_offset = 0
    for patch in sorted(patches, key=lambda item: item["offset"]):
        start = patch["offset"]
        original = patch["before"].encode("utf-8")
        new = patch["after"].encode("utf-8")
        assert start >= cursor and before[start:start + len(original)] == original
        unchanged = before[cursor:start]
        parts.extend((unchanged, new))
        output_offset += len(unchanged)
        reverse.append((output_offset, new, original))
        output_offset += len(new)
        cursor = start + len(original)
    assert b"".join(parts) + before[cursor:] == after
    restored = after
    for offset, new, original in reversed(reverse):
        assert restored[offset:offset + len(new)] == new
        restored = restored[:offset] + original + restored[offset + len(new):]
    assert restored == before


def main(work):
    os.umask(0o077)
    input_plan = list(read_jsonl(work / "final-plan.jsonl"))
    header, footer = input_plan[0], input_plan[-1]
    records = input_plan[1:-1]
    assert footer["scanned"] == header["remaining"] == len(records)
    assert [item["ID"] for item in records] == header["pending_ids"]
    planned = {item["ID"] for item in records if item.get("candidate")}

    save_records = list(read_jsonl(work / "fixture-save-results.jsonl"))
    save_footer = save_records.pop()
    assert save_footer["kind"] == "footer" and save_footer["planned"] == len(planned)
    assert save_footer["task_keys_unchanged"] and save_footer["control_unchanged"]
    assert save_footer["model_attempts_blocked"] == save_footer["mail_attempts_blocked"] == 0
    saves = {item["ID"]: item for item in save_records}
    assert set(saves) == planned and len(saves) == len(save_records)

    editor_requests = list(read_jsonl(work / "editor-validation-requests.jsonl"))
    editor_results = list(read_jsonl(work / "editor-validation-results.jsonl"))
    request_keys = {(item["ID"], item["block_index"]) for item in editor_requests}
    result_keys = {(item["ID"], item["block_index"]) for item in editor_results}
    assert request_keys == result_keys and len(editor_requests) == len(editor_results) == len(result_keys)
    editor = collections.defaultdict(list)
    for result in editor_results:
        editor[result["ID"]].append(result)
    assert set(editor) == planned

    # Read the actual snapshot a second time to ensure that the manifest contains
    # the same source identity, publication date and group that were audited.
    sources = {}
    for source in read_jsonl(work / "source-snapshot.jsonl"):
        if source.get("kind") == "article":
            body = source.pop("post_content")
            assert digest(body.encode("utf-8")) == source["body_sha256"]
            sources[source["ID"]] = source
    assert set(sources) == set(header["pending_ids"])

    diff_dir = work / "diffs"
    diff_dir.mkdir(mode=0o700, exist_ok=True)
    approved, manual, potential, risks, candidate_index = [], [], [], [], []
    yearly = collections.defaultdict(collections.Counter)
    types = collections.Counter()
    classes = collections.Counter()
    article_classes = collections.Counter()
    rejected = []
    hashes = {}

    for record in records:
        article_id = record["ID"]
        source = sources[article_id]
        assert source["body_sha256"] == record["body_sha256"]
        assert source["source_identity"] == record["source_identity"]
        year = source["post_date"][:4]
        yearly[year]["scanned"] += 1
        candidate = record.get("candidate")
        if candidate:
            save = saves[article_id]
            blocks = editor[article_id]
            passed = save["passed"] and all(block["passed"] for block in blocks)
            if passed:
                assert candidate["validation"]["passed"] and save["saved_sha256"] == candidate["after_sha256"]
                before_path = work / "candidates" / f"{article_id}.before.html"
                after_path = work / "candidates" / f"{article_id}.after.html"
                before, after = before_path.read_bytes(), after_path.read_bytes()
                assert digest(before) == candidate["before_sha256"] == source["body_sha256"]
                assert digest(after) == candidate["after_sha256"]
                verify_patches(before, after, candidate["patches"])
                diff_path = diff_dir / f"{article_id}.diff"
                diff_lines = difflib.unified_diff(
                    before.decode("utf-8").splitlines(keepends=True),
                    after.decode("utf-8").splitlines(keepends=True),
                    fromfile=f"{article_id}.before.html", tofile=f"{article_id}.after.html",
                )
                diff = "".join(line if line.endswith("\n") else line + "\n\\ No newline at end of file\n" for line in diff_lines)
                diff_path.write_text(diff, encoding="utf-8")
                for path in (before_path, after_path, diff_path):
                    hashes[str(path.relative_to(work))] = digest(path.read_bytes())
                candidate["files"] = {"before": str(before_path), "after": str(after_path), "diff": str(diff_path)}
                candidate["validation"]["editor"] = blocks
                candidate["validation"]["wp_api"] = save
                candidate["validation"]["reverse_byte_patches_verified"] = True
                candidate["rollback"] = {
                    "original_body": str(before_path), "original_sha256": source["body_sha256"],
                    "require_current_sha256": candidate["after_sha256"],
                    "require_source_group_unchanged": source["translation_groups"],
                }
            else:
                rejected.append({"ID": article_id, "save": save, "editor": blocks})
                for item in record["risks"]:
                    if item["class"] in ("A1", "A2"):
                        item["class"] = "B"
                        item["reason"] += " 隔离 WordPress 保存或实际 Gutenberg 编辑器验收未全部通过，禁止自动执行。"
                record["candidate"] = None
                candidate = None

        if record["risks"]:
            risks.append(record)
            yearly[year]["risk_articles"] += 1
        counts = collections.Counter(item["class"] for item in record["risks"])
        for category, count in counts.items():
            article_classes[category] += 1
            classes[category] += count
            yearly[year][category + "_articles"] += 1
            yearly[year][category + "_issues"] += count
        types.update((item["class"], item["type"]) for item in record["risks"])
        metadata = {key: record[key] for key in ("ID", "title", "date", "modified", "url", "edit_url", "source_identity", "body_sha256", "translation_groups")}
        metadata.update({key: source[key] for key in ("post_status", "post_type", "post_date_gmt", "language", "post_name", "existing_targets")})
        if candidate:
            approved.append(metadata | {"candidate": candidate, "risks": record["risks"]})
            candidate_index.append(metadata | {"A1": counts["A1"], "A2": counts["A2"], "B": counts["B"], "C": counts["C"], "after_sha256": candidate["after_sha256"], "diff": candidate["files"]["diff"]})
            yearly[year]["candidate_articles"] += 1
        if counts["B"]:
            manual.append(metadata | {"risks": [item for item in record["risks"] if item["class"] == "B"], "partial_candidate": bool(candidate)})
        if counts["C"]:
            potential.append(metadata | {"risks": [item for item in record["risks"] if item["class"] == "C"], "partial_candidate": bool(candidate)})

    for filename, data in (("approved-candidates.jsonl", approved), ("risk-inventory.jsonl", risks), ("manual-review.jsonl", manual), ("potential-risk.jsonl", potential), ("fixture-rejections.jsonl", rejected)):
        write_jsonl(work / filename, data)
        hashes[filename] = digest((work / filename).read_bytes())
    columns = ["ID", "title", "date", "url", "edit_url", "A1", "A2", "B", "C", "source_identity", "body_sha256", "after_sha256", "diff"]
    with (work / "candidate-index.csv").open("w", encoding="utf-8-sig", newline="") as stream:
        writer = csv.DictWriter(stream, fieldnames=columns, extrasaction="ignore")
        writer.writeheader()
        writer.writerows(candidate_index)
    review_columns = ["ID", "title", "date", "url", "edit_url", "partial_candidate", "type", "block_index", "block_name", "offset", "length", "original", "reason"]
    with (work / "manual-review-index.csv").open("w", encoding="utf-8-sig", newline="") as stream:
        writer = csv.DictWriter(stream, fieldnames=review_columns, extrasaction="ignore")
        writer.writeheader()
        for article in manual:
            for issue in article["risks"]:
                writer.writerow(article | issue)
    year_columns = ["year", "scanned", "risk_articles", "candidate_articles"] + [category + "_" + unit for category in ("A1", "A2", "B", "C") for unit in ("articles", "issues")]
    with (work / "yearly.csv").open("w", encoding="utf-8-sig", newline="") as stream:
        writer = csv.DictWriter(stream, fieldnames=year_columns)
        writer.writeheader()
        for year, values in sorted(yearly.items()):
            writer.writerow({"year": year} | {key: values[key] for key in year_columns[1:]})
    approved_ids = {item["ID"] for item in approved}
    manual_ids = {item["ID"] for item in manual}
    potential_ids = {item["ID"] for item in potential}
    summary = {
        "scanned": len(records), "risk_articles": len(risks), "no_detected_risk_articles": len(records) - len(risks),
        "candidate_articles": len(approved), "candidate_issues": classes["A1"] + classes["A2"],
        "manual_or_potential_articles": len(manual_ids | potential_ids),
        "candidate_with_residual_risk": len(approved_ids & (manual_ids | potential_ids)),
        "candidate_only_articles": len(approved_ids - (manual_ids | potential_ids)),
        "review_only_articles": len((manual_ids | potential_ids) - approved_ids),
        "classes": {category: {"articles": article_classes[category], "issues": classes[category]} for category in ("A1", "A2", "B", "C")},
        "types": [{"class": category, "type": issue, "count": count} for (category, issue), count in sorted(types.items())],
        "years": {year: dict(values) for year, values in sorted(yearly.items())},
        "offline_structure_candidates": len(planned), "editor_checked_blocks": len(editor_results),
        "editor_passed_blocks": sum(item["passed"] for item in editor_results), "wp_api_passed": sum(item["passed"] for item in save_records),
        "fixture_rejected_articles": len(rejected), "fixture": save_footer,
        "scope_sha256": header["scope_sha256"], "plan": header["plan"], "source_snapshot_sha256": digest((work / "source-snapshot.jsonl").read_bytes()),
    }
    (work / "summary.json").write_text(json.dumps(summary, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    for filename in ("summary.json", "candidate-index.csv", "manual-review-index.csv", "yearly.csv", "fixture-save-results.jsonl", "editor-validation-results.jsonl", "source-snapshot.jsonl.gz"):
        hashes[filename] = digest((work / filename).read_bytes())
    (work / "SHA256SUMS").write_text("".join(f"{sha}  {file}\n" for file, sha in sorted(hashes.items())), encoding="utf-8")
    print(json.dumps(summary, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    if len(sys.argv) != 2:
        raise SystemExit("Usage: p6-structure-report.py <private-audit-directory>")
    main(Path(sys.argv[1]).resolve())
