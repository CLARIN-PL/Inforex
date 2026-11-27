<?php

class PerspectiveRelationAgreementTest extends PHPUnit_Framework_TestCase
{
    public function testSelectedTypesDoNotCompareRelationsWithoutTwoAnnotators()
    {
        $previousDb = $GLOBALS['db'] ?? null;
        $previousCorpus = $GLOBALS['corpus'] ?? null;
        $previousCookies = $_COOKIE;
        $previousPost = $_POST;
        $db = $this->getMockBuilder(DatabaseEmulator::class)->onlyMethods(array('fetch_rows'))->getMock();
        $db->method('fetch_rows')->willReturnCallback(function ($sql) {
            if (strpos($sql, "r.stage = 'final'") !== false
                || strpos($sql, 'AND r.user_id = ?') !== false) {
                throw new RuntimeException('Relation comparison was run without annotators.');
            }
            return array();
        });
        $GLOBALS['db'] = $db;
        $GLOBALS['corpus'] = array('id' => 255);
        $_COOKIE = array(
            '255_relation_lemma_types' => '234,235',
            '255_relations_annotation_lemma_types' => '10'
        );
        $_POST = array();
        try {
            $document = array('id' => 892283, 'corpora' => 255, 'format' => 'plain', 'content' => 'Test document.');
            $page = (new ReflectionClass(Page_report::class))->newInstanceWithoutConstructor();
            $page->template = new Smarty();
            $page->report = $document;
            (new PerspectiveRelation_agreement($page, $document))->execute();

            $this->assertSame('Test document.', $page->get('content_inline'));
        } finally {
            $GLOBALS['db'] = $previousDb;
            $GLOBALS['corpus'] = $previousCorpus;
            $_COOKIE = $previousCookies;
            $_POST = $previousPost;
        }
    }
}
