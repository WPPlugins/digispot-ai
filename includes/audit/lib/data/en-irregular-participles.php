<?php
/**
 * English irregular past participles (readability: passive_ratio()).
 * Regular participles are matched by the /\w+(ed|en)\b/ pattern in
 * Digispot_Text_Analyzer; this list catches common irregulars that pattern
 * misses ("written", "known", "seen", "made"...) or would wrongly flag as
 * non-participles ("gone", "shown").
 *
 * @package Digispot_AI
 * @return string[]
 */

if ( ! defined( 'WPINC' ) ) {
	die;
}

return array(
	'awoken', 'been', 'become', 'begun', 'bent', 'bet', 'bitten', 'bled',
	'blown', 'born', 'bought', 'bound', 'bred', 'broadcast', 'broken',
	'brought', 'built', 'burnt', 'burst', 'bought', 'caught', 'chosen',
	'come', 'cost', 'cut', 'dealt', 'dived', 'done', 'drawn', 'dreamt',
	'driven', 'drunk', 'eaten', 'fallen', 'fed', 'felt', 'fought', 'found',
	'fit', 'fled', 'flown', 'forbidden', 'forgiven', 'forgotten', 'forsaken',
	'frozen', 'given', 'gone', 'gotten', 'grown', 'had', 'heard', 'held',
	'hidden', 'hit', 'held', 'hurt', 'kept', 'knelt', 'knit', 'known', 'laid',
	'led', 'left', 'lent', 'let', 'lain', 'lit', 'lost', 'made', 'meant',
	'met', 'misled', 'mistaken', 'mown', 'overcome', 'overtaken', 'paid',
	'proven', 'put', 'quit', 'read', 'ridden', 'risen', 'run', 'said',
	'sat', 'sawn', 'seen', 'sold', 'sent', 'set', 'sewn', 'shaken', 'shaven',
	'shed', 'shone', 'shot', 'shown', 'shrunk', 'shut', 'sung', 'sunk', 'sat',
	'slept', 'slain', 'slid', 'slung', 'smitten', 'sold', 'sown', 'spoken',
	'sped', 'spent', 'spilt', 'spun', 'spit', 'split', 'spread', 'sprung',
	'stood', 'stolen', 'stuck', 'stung', 'stunk', 'stridden', 'struck',
	'strung', 'striven', 'sworn', 'swept', 'swollen', 'swum', 'swung',
	'taken', 'taught', 'torn', 'told', 'thought', 'thrown', 'thrust', 'trodden',
	'understood', 'undertaken', 'upset', 'woken', 'won', 'worn', 'wound',
	'woven', 'wed', 'wept', 'wet', 'won', 'withdrawn', 'withheld',
	'withstood', 'wound', 'wrung', 'written',
);
