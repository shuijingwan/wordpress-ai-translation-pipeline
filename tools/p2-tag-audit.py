#!/usr/bin/env python3
"""Classify a read-only inventory. Never infer a translation from script or slug."""
import argparse
from collections import Counter, defaultdict
import json
import re


def audit(data):
    tags = {int(t['term_id']): t for t in data['tags']}
    lang_ids = {int(l['term_id']): l['slug'].removeprefix('pll_')
                for l in data['languages'] if l['taxonomy'] == 'term_language'}
    languages, memberships = defaultdict(list), defaultdict(list)
    for link in data['tag_links']:
        tag, term = int(link['tag_id']), int(link['term_id'])
        if link['taxonomy'] == 'term_language':
            languages[tag].append(lang_ids[term])
        else:
            memberships[tag].append(term)
    language = {tag: ls[0] for tag, ls in languages.items() if len(ls) == 1}
    groups = {int(k): g for k, g in data['tag_groups'].items()}
    invalid = {}
    for gid, group in groups.items():
        mapping = group['map']
        if (group['invalid'] or not isinstance(mapping, dict) or
                set(group['physical']) != set(mapping.values()) or
                any(language.get(t) != lang or memberships[t] != [group["term_id"]]
                    for lang, t in mapping.items())):
            invalid[gid] = group
    counts = Counter(int(r['tag_id']) for r in data['tag_article_objects'])
    names = defaultdict(list)
    for tag, lang in language.items():
        names[lang, tags[tag]['name']].append(tag)
    collisions = [{'language': lang, 'name': name,
                   'tags': sorted(ids), 'relations': sum(counts[i] for i in ids)}
                  for (lang, name), ids in sorted(names.items()) if len(ids) > 1]
    same_names = 0
    for gid, group in groups.items():
        if gid in invalid or set(group['map']) != {'zh', 'en'}:
            continue
        if tags[group['map']['zh']]['name'] == tags[group['map']['en']]['name']:
            same_names += 1
    # Script is descriptive evidence only; it never selects any merge candidate.
    review = [tag for tag, lang in language.items()
              if lang == 'en' and re.search(r'[\u3400-\u9fff]', tags[tag]['name'])]
    unlinked = sorted(tag for tag in tags if not memberships[tag])
    primary = {int(l['term_id']): l['slug'] for l in data['languages'] if l['taxonomy'] == 'language'}
    return {'summary': {'tags_by_language': dict(Counter(language.values())),
                        'missing_or_ambiguous_language': len(tags) - len(language),
                        'group_count': len(groups),
                        'valid_group_members': dict(Counter(len(g['map']) for i, g in groups.items() if i not in invalid)),
                        'invalid_groups': len(invalid), 'unlinked': len(unlinked),
                        'exact_name_collision_sets': dict(Counter(c['language'] for c in collisions)),
                        'collision_tag_count': sum(len(c['tags']) for c in collisions),
                        'valid_linked_bilingual_identical_names': same_names,
                        'english_cjk_review_only': len(review),
                        'relations': len(data['tag_article_objects']),
                        'published_relations': sum(r['post_status'] == 'publish' for r in data['tag_article_objects']),
                        'distinct_related_objects': len({r['object_id'] for r in data['tag_article_objects']}),
                        'cross_language_article_relations': sum(language.get(int(r['tag_id'])) != primary.get(int(r['language_id'] or 0)) for r in data['tag_article_objects'])},
            'unlinked_tags': unlinked, 'invalid_groups': invalid,
            'exact_name_collisions': collisions, 'english_cjk_review_only': sorted(review)}


if __name__ == '__main__':
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('inventory')
    args = parser.parse_args()
    with open(args.inventory, encoding='utf-8') as stream:
        print(json.dumps(audit(json.load(stream)), ensure_ascii=False, indent=2))
