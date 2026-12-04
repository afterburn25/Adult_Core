<?php
declare(strict_types=1);

namespace AdultCore\Design;

use RuntimeException;

/**
 * Trusted, image-free starting points for the structured visual builder.
 *
 * These are copied into the browser's private draft model. They never change
 * the active theme, save a draft, publish content, or authorize an asset.
 */
final class ThemeStarterLayouts
{
    public const STARTERS = [
        'noir-gold' => [
            'name' => 'Noir Editorial',
            'description' => 'A confident split hero, editorial feature band and membership close.',
            'best_for' => 'Premium portfolios and creator-led launches',
        ],
        'velvet-plum' => [
            'name' => 'Velvet Spotlight',
            'description' => 'A centered statement, three polished highlights and an intimate story section.',
            'best_for' => 'Personality-forward brands and private clubs',
        ],
        'midnight-teal' => [
            'name' => 'Midnight Cinema',
            'description' => 'A cinematic reverse hero, benefits panel and expandable visitor guide.',
            'best_for' => 'Video-first libraries and modern studios',
        ],
        'rose-ivory' => [
            'name' => 'Rose Magazine',
            'description' => 'A light editorial cover, issue-style cards and a refined invitation.',
            'best_for' => 'Editorial collections and softer luxury brands',
        ],
    ];

    /** @return array<string,array{name:string,description:string,best_for:string,layout:array}> */
    public static function all(): array
    {
        $starters=[];
        foreach (self::STARTERS as $id=>$details) {
            $starters[$id]=$details+['layout'=>self::layout($id)];
        }
        return $starters;
    }

    public static function layout(string $id): array
    {
        $layout=match ($id) {
            'noir-gold' => self::noir(),
            'velvet-plum' => self::velvet(),
            'midnight-teal' => self::midnight(),
            'rose-ivory' => self::rose(),
            default => throw new RuntimeException('Unknown professional starter layout.'),
        };
        return VisualLayout::validate($layout);
    }

    private static function text(
        string $text,
        int $size,
        string $heading='body',
        string $color='inherit',
        string $weight='normal',
        string $align='left',
        string $font='inherit'
    ): array {
        return [
            'type'=>'text','text'=>$text,'size'=>$size,'align'=>$align,
            'font'=>$font,'color'=>$color,'weight'=>$weight,'heading'=>$heading,
        ];
    }

    private static function button(string $label,string $target='/join',string $variant='solid',string $align='left'): array
    {
        return ['type'=>'button','label'=>$label,'target'=>$target,'variant'=>$variant,'align'=>$align];
    }

    private static function effects(string $entrance='rise',int $delay=0,string $shadow='none',string $hover='none'): array
    {
        return ['entrance'=>$entrance,'duration'=>600,'delay'=>$delay,'shadow'=>$shadow,'hover'=>$hover];
    }

    private static function membership(string $background,string $align='center'): array
    {
        return [
            'type'=>'member_links','title'=>'Step inside','body'=>'Invite visitors to join, return to their account, or explore the member library.',
            'actions'=>['join','login','library'],'background'=>$background,'align'=>$align,
        ];
    }

    private static function noir(): array
    {
        return ['version'=>1,'rows'=>[
            [
                'columns'=>[
                    ['width'=>7,'elements'=>[
                        self::text('PRIVATE EDITION',14,'body','gold','bold','left','sans'),
                        self::text('Make the first impression unmistakably yours.',64,'h2','white','bold','left','serif'),
                        self::text('Replace this copy with a concise promise, then guide visitors toward your newest collection or membership.',20,'body','muted'),
                        self::button('Explore membership'),
                        self::button('View the collection','/members/library','outline'),
                    ]],
                    ['width'=>5,'elements'=>[
                        ['type'=>'callout','title'=>'This week','body'=>'Use this panel for a release note, featured update or short editorial message.','background'=>'slate','align'=>'left','effects'=>self::effects('fade',100,'soft','lift')],
                    ]],
                ],
                'gap'=>40,'padding'=>48,'tablet_padding'=>32,'phone_padding'=>24,'phone_order'=>'normal','vertical_align'=>'center',
                'background'=>'ink','background_gradient'=>['from'=>'#0e0c0d','to'=>'#2d2421','angle'=>135],
                'effects'=>self::effects('fade'),
            ],
            [
                'columns'=>[
                    ['width'=>4,'elements'=>[
                        self::text('01',18,'body','gold','bold'),
                        self::text('Distinct point of view',28,'h3','white','bold','left','serif'),
                        self::text('Describe what makes this space different in one direct, memorable thought.',16,'body','muted'),
                    ]],
                    ['width'=>4,'elements'=>[
                        self::text('02',18,'body','gold','bold'),
                        self::text('Considered releases',28,'h3','white','bold','left','serif'),
                        self::text('Set expectations for the kind of work and release rhythm visitors will find.',16,'body','muted'),
                    ]],
                    ['width'=>4,'elements'=>[
                        self::text('03',18,'body','gold','bold'),
                        self::text('Member access',28,'h3','white','bold','left','serif'),
                        self::text('Explain the clearest benefit of joining without overloading the page.',16,'body','muted'),
                    ]],
                ],
                'gap'=>28,'padding'=>36,'background'=>'slate','effects'=>self::effects('rise',100),
            ],
            [
                'columns'=>[
                    ['width'=>5,'elements'=>[
                        self::text('THE STORY',14,'body','gold','bold','left','sans'),
                        self::text('A quieter section for the details that build trust.',42,'h2','white','bold','left','serif'),
                    ]],
                    ['width'=>7,'elements'=>[
                        self::text('Share the perspective behind your work, how often the collection changes, and what a visitor can expect after joining. Keep this section personal and specific.',18,'body','muted'),
                        ['type'=>'divider','width'=>35,'weight'=>2,'color'=>'gold'],
                        self::button('Read more','/','outline'),
                    ]],
                ],
                'gap'=>40,'padding'=>44,'phone_order'=>'normal','vertical_align'=>'center','background'=>'ink',
            ],
            [
                'columns'=>[['width'=>12,'elements'=>[self::membership('burgundy')]]],
                'gap'=>16,'padding'=>32,'background'=>'ink','effects'=>self::effects('rise',100,'glow'),
            ],
        ]];
    }

    private static function velvet(): array
    {
        return ['version'=>1,'rows'=>[
            [
                'columns'=>[['width'=>12,'elements'=>[
                    self::text('WELCOME TO THE INNER CIRCLE',14,'body','rose','bold','center','sans'),
                    self::text('A bold stage for your most magnetic work.',64,'h2','white','bold','center','serif'),
                    self::text('Lead with a clear invitation, a little mystery and one unmistakable next step.',20,'body','muted','normal','center'),
                    self::button('Join the club','/join','solid','center'),
                ]]],
                'gap'=>16,'padding'=>56,'tablet_padding'=>36,'phone_padding'=>24,'background'=>'plum',
                'background_gradient'=>['from'=>'#140c21','to'=>'#52235a','angle'=>180],
                'effects'=>self::effects('zoom',0,'glow'),
            ],
            [
                'columns'=>[
                    ['width'=>4,'elements'=>[['type'=>'callout','title'=>'Curated','body'=>'Feature a small, intentional collection rather than an endless feed.','background'=>'ink','align'=>'center','effects'=>self::effects('rise',0,'soft','lift')]]],
                    ['width'=>4,'elements'=>[['type'=>'callout','title'=>'Personal','body'=>'Use this card to describe the voice and perspective behind the work.','background'=>'plum','align'=>'center','effects'=>self::effects('rise',100,'glow','lift')]]],
                    ['width'=>4,'elements'=>[['type'=>'callout','title'=>'Private','body'=>'Tell prospective members what becomes available after they join.','background'=>'ink','align'=>'center','effects'=>self::effects('rise',200,'soft','lift')]]],
                ],
                'gap'=>20,'padding'=>32,'background'=>'slate',
            ],
            [
                'columns'=>[
                    ['width'=>7,'elements'=>[
                        self::text('BEHIND THE WORK',14,'body','rose','bold','left','sans'),
                        self::text('Let the personality behind the collection take focus.',44,'h2','white','bold','left','serif'),
                        self::text('Use a short origin story, creative philosophy or note to members. This layout keeps the writing prominent while the side panel makes the offer easy to scan.',18,'body','muted'),
                    ]],
                    ['width'=>5,'elements'=>[
                        ['type'=>'benefits','title'=>'Inside membership','items'=>['New releases in one private library','A direct account and recovery path','A focused space without feed clutter'],'variant'=>'outlined','effects'=>self::effects('fade',100,'soft')],
                        self::button('See the library','/members/library','outline'),
                    ]],
                ],
                'gap'=>36,'padding'=>44,'phone_order'=>'normal','vertical_align'=>'center','background'=>'plum',
            ],
            [
                'columns'=>[['width'=>12,'elements'=>[self::membership('ink')]]],
                'gap'=>16,'padding'=>32,'background'=>'plum','effects'=>self::effects('rise',100,'glow'),
            ],
        ]];
    }

    private static function midnight(): array
    {
        return ['version'=>1,'rows'=>[
            [
                'columns'=>[
                    ['width'=>5,'elements'=>[
                        ['type'=>'callout','title'=>'Now showing','body'=>'Spotlight the current release, season or featured member collection here.','background'=>'slate','align'=>'left','effects'=>self::effects('fade',0,'glow','lift')],
                    ]],
                    ['width'=>7,'elements'=>[
                        self::text('A MODERN PRIVATE STUDIO',14,'body','violet','bold','left','sans'),
                        self::text('Give every release the space to feel cinematic.',60,'h2','white','bold','left','sans'),
                        self::text('A sharp, video-first composition with strong hierarchy and a direct path into the member experience.',20,'body','muted'),
                        self::button('Enter the library','/members/library'),
                    ]],
                ],
                'gap'=>40,'padding'=>48,'tablet_padding'=>32,'phone_padding'=>24,'phone_order'=>'reverse','vertical_align'=>'center','background'=>'ink',
                'background_gradient'=>['from'=>'#061827','to'=>'#174a55','angle'=>45],
                'effects'=>self::effects('fade'),
            ],
            [
                'columns'=>[
                    ['width'=>5,'elements'=>[
                        self::text('BUILT FOR FOCUS',14,'body','violet','bold','left','sans'),
                        self::text('Keep the experience simple, private and easy to navigate.',40,'h2','white','bold','left','sans'),
                    ]],
                    ['width'=>7,'elements'=>[
                        ['type'=>'benefits','title'=>'What visitors can expect','items'=>['A clear route to the latest collection','Secure account access for returning members','A responsive library across desktop and mobile','Simple recovery when a member needs help'],'variant'=>'check','effects'=>self::effects('rise',100,'soft')],
                    ]],
                ],
                'gap'=>36,'padding'=>40,'phone_order'=>'normal','vertical_align'=>'center','background'=>'slate',
            ],
            [
                'columns'=>[
                    ['width'=>7,'elements'=>[
                        ['type'=>'accordion','items'=>[
                            ['title'=>'What is released here?','body'=>'Replace this answer with a concise description of your library and release format.','open'=>true],
                            ['title'=>'How does membership work?','body'=>'Explain the membership path, access expectations and renewal terms in plain language.','open'=>false],
                            ['title'=>'Where do returning members go?','body'=>'Point members to account access and the private library.','open'=>false],
                        ],'variant'=>'filled','effects'=>self::effects('rise',0,'soft')],
                    ]],
                    ['width'=>5,'elements'=>[
                        self::text('VISITOR GUIDE',14,'body','violet','bold','left','sans'),
                        self::text('Answer the essentials before visitors need to ask.',36,'h2','white','bold','left','sans'),
                        self::button('Create an account','/join','outline'),
                    ]],
                ],
                'gap'=>36,'padding'=>40,'phone_order'=>'normal','vertical_align'=>'center','background'=>'ink',
            ],
            [
                'columns'=>[['width'=>12,'elements'=>[self::membership('slate')]]],
                'gap'=>16,'padding'=>32,'background'=>'ink','effects'=>self::effects('rise',100,'glow'),
            ],
        ]];
    }

    private static function rose(): array
    {
        return ['version'=>1,'rows'=>[
            [
                'columns'=>[
                    ['width'=>8,'elements'=>[
                        self::text('THE PRIVATE EDITION',14,'body','rose','bold','left','sans'),
                        self::text('An editorial home for work worth lingering over.',64,'h2','ink','bold','left','serif'),
                        self::text('Introduce the current collection with warmth, clarity and a magazine-inspired sense of pace.',20,'body','ink'),
                        self::button('Discover the edition'),
                    ]],
                    ['width'=>4,'elements'=>[
                        ['type'=>'callout','title'=>'Editor’s note','body'=>'Add a timely personal note, release announcement or welcome for new visitors.','background'=>'ivory','align'=>'left','effects'=>self::effects('fade',100,'soft','lift')],
                    ]],
                ],
                'gap'=>36,'padding'=>48,'tablet_padding'=>32,'phone_padding'=>24,'phone_order'=>'normal','vertical_align'=>'center','background'=>'ivory',
                'background_gradient'=>['from'=>'#f5ebdf','to'=>'#e8cbd1','angle'=>135],
                'effects'=>self::effects('fade'),
            ],
            [
                'columns'=>[
                    ['width'=>4,'elements'=>[
                        self::text('FEATURE 01',13,'body','rose','bold','left','sans'),
                        self::text('The latest release',30,'h3','ink','bold','left','serif'),
                        self::text('Use this card to summarize the newest addition in a sentence or two.',16,'body','ink'),
                    ]],
                    ['width'=>4,'elements'=>[
                        self::text('FEATURE 02',13,'body','rose','bold','left','sans'),
                        self::text('From the archive',30,'h3','ink','bold','left','serif'),
                        self::text('Bring an older favorite forward and give visitors another route into the work.',16,'body','ink'),
                    ]],
                    ['width'=>4,'elements'=>[
                        self::text('FEATURE 03',13,'body','rose','bold','left','sans'),
                        self::text('For members',30,'h3','ink','bold','left','serif'),
                        self::text('Set one clear expectation for the private experience after joining.',16,'body','ink'),
                    ]],
                ],
                'gap'=>24,'padding'=>36,'background'=>'ivory','effects'=>self::effects('rise',100),
            ],
            [
                'columns'=>[
                    ['width'=>7,'elements'=>[
                        self::text('ABOUT THE EDITION',14,'body','rose','bold','left','sans'),
                        self::text('Create a rhythm between statement pieces and thoughtful detail.',42,'h2','ink','bold','left','serif'),
                        self::text('Use this area for a short editorial introduction. Explain the point of view, the release cadence and why membership is worth returning to.',18,'body','ink'),
                    ]],
                    ['width'=>5,'elements'=>[
                        ['type'=>'benefits','title'=>'Membership includes','items'=>['A private collection in one place','Easy access from any supported device','A direct route back to account and library'],'variant'=>'outlined','effects'=>self::effects('fade',100,'soft')],
                        self::button('Join the edition','/join','outline'),
                    ]],
                ],
                'gap'=>36,'padding'=>44,'phone_order'=>'normal','vertical_align'=>'center','background'=>'ivory',
            ],
            [
                'columns'=>[['width'=>12,'elements'=>[self::membership('ivory')]]],
                'gap'=>16,'padding'=>32,'background'=>'ivory','effects'=>self::effects('rise',100,'soft'),
            ],
        ]];
    }
}
