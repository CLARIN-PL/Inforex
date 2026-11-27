<?php
/** Import the 2026-11-27 CCL emotion pre-annotation package into a private corpus. */

declare(strict_types=1);

$options = getopt('', array('app-root:', 'package:', 'import'));
$appRoot = realpath($options['app-root'] ?? dirname(__DIR__, 2));
$package = realpath($options['package'] ?? '');
if (!$appRoot || !$package || !is_file($package . '/document_id_map.csv')
    || !is_file($package . '/pseudolabels.csv')) {
    fwrite(STDERR, "Usage: php import-emotion-gpt51-ccl.php --package=DIR [--app-root=DIR] [--import]\n");
    exit(1);
}

require_once $appRoot . '/engine/settings.php';
Config::Cfg()->put_path_engine($appRoot . '/engine');
Config::Cfg()->put_localConfigFilename($appRoot . '/config/config.local.php');
Config::Cfg()->put_user(185);
Config::Cfg()->put_insertSentenceTags(false);

$db = new Database(Config::Cfg()->get_dsn(), false);
$GLOBALS['db'] = $db;

function readCsvRows(string $path): array
{
    $file = fopen($path, 'rb');
    $header = fgetcsv($file);
    $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
    $rows = array();
    while (($values = fgetcsv($file)) !== false) {
        if (count($values) !== count($header)) {
            throw new RuntimeException("Invalid CSV row in $path");
        }
        $rows[] = array_combine($header, $values);
    }
    fclose($file);
    return $rows;
}

function documentDetails(string $path): array
{
    $xml = new DOMDocument();
    if (!$xml->load($path, LIBXML_NONET)) {
        throw new RuntimeException("Cannot parse CCL: $path");
    }
    $metadata = array();
    foreach ($xml->getElementsByTagName('prop') as $prop) {
        $metadata[$prop->getAttribute('key')] = $prop->textContent;
    }
    $annotations = array();
    foreach ($xml->getElementsByTagName('ann') as $ann) {
        $id = trim($ann->textContent);
        if ($id === '' || $id === '0') {
            continue;
        }
        $label = $ann->getAttribute('chan');
        if (isset($annotations[$id]) && $annotations[$id] !== $label) {
            throw new RuntimeException("Conflicting label for annotation $id in $path");
        }
        $annotations[$id] = $label;
    }
    return array($metadata, $annotations, $xml->getElementsByTagName('tok')->length);
}

class EmotionCclImporter extends WCclImport
{
    private $typeIds;

    public function __construct(array $typeIds)
    {
        parent::__construct();
        $this->typeIds = $typeIds;
    }

    public function importAnnotations($annotationMap, $report, $stage = 'new')
    {
        global $db;
        $rows = array();
        $lemmas = array();
        foreach ($annotationMap as $sentence) {
            foreach ($sentence as $channel => $groups) {
                if (!isset($this->typeIds[$channel])) {
                    throw new RuntimeException("Unknown CCL channel: $channel");
                }
                $typeId = $this->typeIds[$channel];
                foreach ($groups as $annotations) {
                    if (!is_array($annotations)) {
                        continue;
                    }
                    foreach ($annotations as $annotation) {
                        $from = (int)$annotation['from'];
                        $text = $annotation['text'];
                        $length = mb_strlen(preg_replace('/\s+/u', '', $text), 'UTF-8');
                        if ($length < 1) {
                            throw new RuntimeException('Empty CCL annotation');
                        }
                        $to = $from + $length - 1;
                        $key = "$from:$to:$typeId";
                        if (isset($lemmas[$key])) {
                            throw new RuntimeException("Duplicate CCL annotation span: $key");
                        }
                        $rows[] = array($report->id, $typeId, $from, $to, $text,
                            $report->user_id, $stage, 'bootstrapping');
                        $lemmas[$key] = $annotation['lemma'];
                    }
                }
            }
        }
        foreach (array_chunk($rows, 100) as $batch) {
            $sql = 'INSERT INTO reports_annotations_optimized '
                . '(`report_id`,`type_id`,`from`,`to`,`text`,`user_id`,`creation_time`,`stage`,`source`) VALUES '
                . implode(',', array_fill(0, count($batch), '(?,?,?,?,?,?,NOW(),?,?)'));
            $db->execute($sql, array_merge(...$batch));
        }

        $stored = $db->fetch_rows('SELECT id, `from`, `to`, type_id FROM reports_annotations_optimized WHERE report_id = ?',
            array($report->id));
        if (count($stored) !== count($rows)) {
            throw new RuntimeException("Annotation count mismatch for report {$report->id}");
        }
        $lemmaRows = array();
        foreach ($stored as $storedRow) {
            $key = "{$storedRow['from']}:{$storedRow['to']}:{$storedRow['type_id']}";
            if (!array_key_exists($key, $lemmas)) {
                throw new RuntimeException("Missing lemma for annotation $key");
            }
            $lemmaRows[] = array($storedRow['id'], $lemmas[$key]);
        }
        foreach (array_chunk($lemmaRows, 100) as $batch) {
            $sql = 'INSERT INTO reports_annotations_lemma (report_annotation_id, lemma) VALUES '
                . implode(',', array_fill(0, count($batch), '(?,?)'));
            $db->execute($sql, array_merge(...$batch));
        }
    }
}

$name = 'EMO GPT-5.1 - sugestie zdaniowe (2026-11-27)';
$description = 'Syntetyczne sugestie emocji GPT-5.1 do weryfikacji; 22 dokumenty i 3300 anotacji zdaniowych. Źródło: paczka CCL od Mateusza Gniewkowskiego, 27.11.2026. Etykiety referencyjne usunięte. Podkorpusy train/test odpowiadają foldowi 0.';
$ownerId = 185;
$setId = 149;

$map = readCsvRows($package . '/document_id_map.csv');
$labelsByDocument = array();
foreach (readCsvRows($package . '/pseudolabels.csv') as $row) {
    $id = $row['inforex_doc_id'];
    $annotationId = $row['annotation_id'];
    if (isset($labelsByDocument[$id][$annotationId])) {
        throw new RuntimeException("Duplicate CSV annotation $annotationId");
    }
    $labelsByDocument[$id][$annotationId] = $row['label_raw'];
}

if (count($map) !== 22 || array_sum(array_map('count', $labelsByDocument)) !== 3300) {
    throw new RuntimeException('Unexpected document or annotation count in package');
}

$documents = array();
$types = array();
$splits = array('train' => 0, 'test' => 0);
foreach ($map as $row) {
    $id = $row['inforex_doc_id'];
    $split = $row['split_fold0'];
    if (!isset($splits[$split]) || isset($documents[$id])) {
        throw new RuntimeException("Invalid split or duplicate document $id");
    }
    $path = "$package/$split/emotion_gpt51_pseudolabel_cclxml/documents/$id.xml";
    if (!is_file($path)) {
        throw new RuntimeException("Missing CCL file: $path");
    }
    list($metadata, $annotations, $tokenCount) = documentDetails($path);
    $csvAnnotations = $labelsByDocument[$id] ?? array();
    ksort($annotations);
    ksort($csvAnnotations);
    if ($annotations !== $csvAnnotations) {
        throw new RuntimeException("CCL and CSV labels differ for $id");
    }
    if (count($annotations) !== (int)$row['annotations']
        || count($annotations) !== (int)$row['sentence_units']
        || ($metadata['split'] ?? '') !== $split
        || ($metadata['id'] ?? '') !== $id) {
        throw new RuntimeException("Invalid CCL metadata or counts for $id");
    }
    foreach ($annotations as $type) {
        $types[$type] = true;
    }
    $documents[$id] = array('path' => $path, 'split' => $split, 'metadata' => $metadata,
        'annotations' => count($annotations), 'tokens' => $tokenCount);
    $splits[$split]++;
}

if ($splits !== array('train' => 17, 'test' => 5) || count($types) !== 21) {
    throw new RuntimeException('Unexpected splits or emotion types');
}
$typeNames = array_keys($types);
$placeholders = implode(',', array_fill(0, count($typeNames), '?'));
$typeRows = $db->fetch_rows("SELECT name, group_id, annotation_type_id FROM annotation_types WHERE name IN ($placeholders)", $typeNames);
if (count($typeRows) !== count($typeNames)) {
    throw new RuntimeException('CCL labels are missing or ambiguous in annotation_types');
}
$typeIds = array();
foreach ($typeRows as $type) {
    if ((int)$type['group_id'] !== $setId || !isset($types[$type['name']])) {
        throw new RuntimeException('CCL label is outside the expected EMO annotation set');
    }
    $typeIds[$type['name']] = (int)$type['annotation_type_id'];
}
if ((int)$db->fetch_one('SELECT COUNT(*) FROM users WHERE user_id = ?', array($ownerId)) !== 1
    || (int)$db->fetch_one('SELECT COUNT(*) FROM annotation_sets WHERE annotation_set_id = ?', array($setId)) !== 1) {
    throw new RuntimeException('Missing owner or annotation set');
}
if ((int)$db->fetch_one('SELECT COUNT(*) FROM corpora WHERE name = ?', array($name)) !== 0) {
    throw new RuntimeException('Corpus already exists; import is intentionally not repeatable');
}

echo "Preflight OK: 22 documents, 3300 annotations, 21 labels, train=17, test=5, owner=185, stage=new\n";
if (!isset($options['import'])) {
    exit(0);
}

$db->insert('corpora', array('name' => $name, 'description' => $description,
    'public' => 0, 'user_id' => $ownerId, 'date_created' => date('Y-m-d H:i:s')));
$corpusId = (int)$db->last_id();
echo "Created corpus $corpusId\n";
$db->insert('annotation_sets_corpora', array('annotation_set_id' => $setId, 'corpus_id' => $corpusId));
foreach (array('preview', 'annotator', 'metadata', 'tokenization', 'viewer') as $perspective) {
    $db->insert('corpus_and_report_perspectives', array('corpus_id' => $corpusId,
        'perspective_id' => $perspective, 'access' => 'loggedin'));
}
$subcorpora = array();
foreach (array('train', 'test') as $split) {
    $subcorpora[$split] = DbCorpus::createSubcopus($corpusId, $split, 'Fold 0: ' . $split);
}

$importer = new EmotionCclImporter($typeIds);
foreach ($documents as $id => $item) {
    $metadata = $item['metadata'];
    $report = new TableReport();
    $report->corpora = $corpusId;
    $report->subcorpus_id = $subcorpora[$item['split']];
    $report->date = date('Y-m-d');
    $report->title = $metadata['title'] ?? $id;
    $report->source = $metadata['source'] ?? 'synthetic_preannotation:openai/gpt-5.1';
    $report->author = $metadata['author'] ?? null;
    $report->type = 1;
    $report->status = 2;
    $report->user_id = $ownerId;
    $report->format_id = 1;
    $report->filename = $id . '.xml';
    if (!$importer->importCcl($report, $item['path'], 'new')) {
        throw new RuntimeException("CCL import failed for $id in corpus $corpusId");
    }
    $db->execute('UPDATE reports SET tokenization = ? WHERE id = ?',
        array($metadata['tokenization'] ?? null, $report->id));
    $actualAnnotations = (int)$db->fetch_one(
        "SELECT COUNT(*) FROM reports_annotations_optimized WHERE report_id = ? AND user_id = ? AND stage = 'new' AND source = 'bootstrapping'",
        array($report->id, $ownerId));
    $actualTokens = (int)$db->fetch_one('SELECT COUNT(*) FROM tokens WHERE report_id = ?', array($report->id));
    $actualLemmas = (int)$db->fetch_one(
        'SELECT COUNT(*) FROM reports_annotations_lemma l JOIN reports_annotations_optimized a ON a.id = l.report_annotation_id WHERE a.report_id = ? AND CHAR_LENGTH(TRIM(l.lemma)) > 0',
        array($report->id));
    $allAnnotations = $db->fetch_rows('SELECT `from`, `to`, text FROM reports_annotations_optimized WHERE report_id = ?',
        array($report->id));
    if ($actualAnnotations !== $item['annotations'] || $actualTokens !== $item['tokens']
        || $actualLemmas !== $item['annotations'] || count($allAnnotations) !== $item['annotations']) {
        throw new RuntimeException("Incomplete import for $id: annotations $actualAnnotations/{$item['annotations']}, tokens $actualTokens/{$item['tokens']}");
    }
    $html = new HtmlStr2($db->fetch_one('SELECT content FROM reports WHERE id = ?', array($report->id)));
    foreach ($allAnnotations as $annotation) {
        $actual = preg_replace('/\s+/u', '', $html->getText((int)$annotation['from'], (int)$annotation['to']));
        $expected = preg_replace('/\s+/u', '', $annotation['text']);
        if ($actual !== $expected) {
            throw new RuntimeException("Annotation text does not match its range in report {$report->id}");
        }
    }
    echo "$id => {$report->id}: {$item['annotations']} annotations, {$item['tokens']} tokens\n";
}
echo "IMPORT COMPLETE: corpus=$corpusId, documents=22, annotations=3300, stage=new, user=tnaskret\n";
