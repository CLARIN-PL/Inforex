<?php
/** Verify an imported emotion CCL corpus, including every visible annotation span. */

declare(strict_types=1);

$options = getopt('', array('app-root:', 'corpus-id:'));
$appRoot = realpath($options['app-root'] ?? dirname(__DIR__, 2));
$corpusId = (int)($options['corpus-id'] ?? 0);
if (!$appRoot || $corpusId < 1) {
    fwrite(STDERR, "Usage: php verify-emotion-gpt51-ccl.php --corpus-id=ID [--app-root=DIR]\n");
    exit(1);
}
require_once $appRoot . '/engine/settings.php';
Config::Cfg()->put_path_engine($appRoot . '/engine');
Config::Cfg()->put_localConfigFilename($appRoot . '/config/config.local.php');
$db = new Database(Config::Cfg()->get_dsn(), false);
$GLOBALS['db'] = $db;

$corpus = $db->fetch('SELECT id, name, user_id, public FROM corpora WHERE id = ?', array($corpusId));
if (!$corpus || (int)$corpus['user_id'] !== 185 || (int)$corpus['public'] !== 0) {
    throw new RuntimeException('Corpus owner or visibility is unexpected');
}
$reports = $db->fetch_rows('SELECT r.id, r.filename, r.content, s.name AS split FROM reports r '
    . 'JOIN corpus_subcorpora s ON s.subcorpus_id = r.subcorpus_id WHERE r.corpora = ? AND r.deleted = 0',
    array($corpusId));
$splitCounts = array('train' => 0, 'test' => 0);
$annotationCount = 0;
$tokenCount = 0;
foreach ($reports as $report) {
    $split = $report['split'];
    if (!isset($splitCounts[$split])) {
        throw new RuntimeException('Unexpected subcorpus');
    }
    $splitCounts[$split]++;
    $html = new HtmlStr2($report['content']);
    $annotations = $db->fetch_rows('SELECT a.id, a.`from`, a.`to`, a.text, a.user_id, a.stage, a.source, '
        . 'at.group_id, l.lemma FROM reports_annotations_optimized a '
        . 'JOIN annotation_types at ON at.annotation_type_id = a.type_id '
        . 'LEFT JOIN reports_annotations_lemma l ON l.report_annotation_id = a.id WHERE a.report_id = ?',
        array($report['id']));
    foreach ($annotations as $annotation) {
        if ((int)$annotation['user_id'] !== 185 || $annotation['stage'] !== 'new'
            || $annotation['source'] !== 'bootstrapping' || (int)$annotation['group_id'] !== 149
            || trim((string)$annotation['lemma']) === '') {
            throw new RuntimeException("Invalid annotation metadata: {$annotation['id']}");
        }
        $actual = preg_replace('/\s+/u', '', $html->getText((int)$annotation['from'], (int)$annotation['to']));
        $expected = preg_replace('/\s+/u', '', $annotation['text']);
        if ($actual !== $expected) {
            throw new RuntimeException("Wrong text range for annotation {$annotation['id']}");
        }
    }
    $annotationCount += count($annotations);
    $tokenCount += (int)$db->fetch_one('SELECT COUNT(*) FROM tokens WHERE report_id = ?', array($report['id']));
}
if (count($reports) !== 22 || $splitCounts !== array('train' => 17, 'test' => 5)
    || $annotationCount !== 3300 || $tokenCount !== 62018) {
    throw new RuntimeException('Unexpected totals after import');
}
echo "VERIFIED corpus=$corpusId documents=22 train=17 test=5 annotations=3300 tokens=62018; all spans and lemmas valid\n";
