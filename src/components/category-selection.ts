import { Component, input, output } from '@angular/core';
import { CATEGORY_LABELS, type TalkCategory, type TalkKind, type TalkTag } from '../api';

@Component({
  selector: 'section[appCategorySelection]',
  templateUrl: './category-selection.html',
})
export class CategorySelection {
  readonly categories = input.required<TalkCategory[]>();
  readonly tags = input.required<TalkTag[]>();
  readonly selectCategory = output<TalkKind>();
  readonly selectTag = output<string>();
  readonly labels = CATEGORY_LABELS;
}
