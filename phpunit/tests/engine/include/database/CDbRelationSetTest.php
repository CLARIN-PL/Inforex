<?php

class CDbRelationSetTest extends PHPUnit_Framework_TestCase
{
    public function testRelationAgreementWithNoRelations()
    {
        $previousDb = $GLOBALS['db'] ?? null;
        $db = $this->getMockBuilder(DatabaseEmulator::class)->onlyMethods(array('fetch_rows'))->getMock();
        $db->expects($this->exactly(2))->method('fetch_rows')->willReturn(array());
        $GLOBALS['db'] = $db;
        try {
            $this->assertSame(array(), DbRelationSet::getRelationAgreement(892283, array(234), 1, 2, array(), array(10)));
        } finally {
            $GLOBALS['db'] = $previousDb;
        }
    }

    public function testRelationAgreementComparesExistingRelations()
    {
        $previousDb = $GLOBALS['db'] ?? null;
        $db = $this->getMockBuilder(DatabaseEmulator::class)->onlyMethods(array('fetch_rows'))->getMock();
        $db->method('fetch_rows')->willReturnCallback(function ($sql, $params) {
            if (strpos($sql, "r.stage = 'agreement'") !== false) {
                $userId = $params[count($params) - 2];
                return array(array(
                    'id' => $userId + 100, 'user_id' => $userId, 'relation_type_id' => $userId,
                    'relation_name' => 'type_' . $userId,
                    'source_text' => 'A', 'source_from' => 1, 'source_to' => 2,
                    'annotation_source_id' => 10, 'annotation_source_type_id' => 10,
                    'annotation_source_name' => 'person',
                    'target_text' => 'B', 'target_from' => 5, 'target_to' => 6,
                    'annotation_target_id' => 20, 'annotation_target_type_id' => 10,
                    'annotation_target_name' => 'person'
                ));
            }
            if (strpos($sql, 'FROM annotation_types at WHERE') !== false) {
                return array(array('annotation_set_id' => 1, 'annotation_subset_id' => 2, 'annotation_type_id' => 10));
            }
            if (strpos($sql, 'FROM relations_groups rg') !== false) {
                return array(array('relation_type_id' => 1, 'name' => 'type_1'),
                    array('relation_type_id' => 2, 'name' => 'type_2'));
            }
            throw new RuntimeException('Unexpected query: ' . $sql);
        });
        $GLOBALS['db'] = $db;
        try {
            $relations = DbRelationSet::getRelationAgreement(892283, array(1, 2), 1, 2, array(), array(10));
            $this->assertCount(1, $relations);
            $relation = reset($relations);
            $this->assertSame(101, $relation['relation_id']);
            $this->assertSame(1, $relation['user_a_id']);
            $this->assertSame(2, $relation['user_b_id']);
            $this->assertSame('a_and_b', $relation['user_agreement']);
            $this->assertSame(array('only_a', 'only_b'), array_column($relation['all_relations'], 'agreement'));
            $this->assertFalse($relation['only_finals']);
        } finally {
            $GLOBALS['db'] = $previousDb;
        }
    }
}
