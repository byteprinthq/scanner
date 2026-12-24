<?php

return [
    'server' => [
        'scanner' => [
            'away' => '已隔离 :file',
            'back' => '已恢复 :file',
            'delete' => '已删除隔离中的 :file',
            'fine' => '已将 :file 标记为无害',
            'not_fine' => '已取消 :file 的无害标记',
            'stop' => '因 :file 有害,已停止服务器',
        ],
    ],
    'admin' => [
        'scanner' => [
            'rule' => '已开启或关闭扫描规则 :rule',
            'own' => '已保存扫描规则 :name',
            'own_gone' => '已删除一条扫描规则',
            'list' => '已添加校验和列表 :name',
        ],
    ],
];
